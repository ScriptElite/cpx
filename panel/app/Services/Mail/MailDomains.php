<?php

namespace App\Services\Mail;

use App\Enums\MailDomainStatus;
use App\Jobs\DeleteMailDomain;
use App\Jobs\PurgeMailbox;
use App\Jobs\SyncMailDomain;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\MailForwarder;
use App\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 为域名开启和关闭邮件，并管理其邮箱和转发器，然后排队执行
 * 让邮件服务器跟随的 agent 工作。
 */
class MailDomains
{
    /** 撤销可用的时长，单位为秒；移除的邮件会保留这么久。 */
    public const UNDO_SECONDS = 600;

    public function __construct(
        private readonly MailSettings $settings,
        private readonly MailDns $dns,
    ) {}

    /**
     * 为域名开启邮件。刚被关闭邮件的域名会连同其邮箱一起
     * 恢复。
     */
    public function enable(string $name, ?Site $site = null): MailDomain
    {
        $domain = MailDomain::where('name', $name)->first();
        if ($domain !== null) {
            if ($domain->status === MailDomainStatus::Deleting) {
                $this->restore($domain);
            }

            return $domain;
        }
        $site ??= Site::where('domain', $name)->first();
        $domain = MailDomain::create(['name' => $name, 'site_id' => $site?->id, 'status' => MailDomainStatus::Syncing]);
        SyncMailDomain::dispatch($domain);

        return $domain;
    }

    /**
     * 与 cPanel 和 Plesk 类似，新站点在邮件服务器搭建完成后
     * 即获得邮件功能，除非管理员已关闭该功能。
     */
    public function forSite(Site $site): ?MailDomain
    {
        if (! $this->settings->autoEnable() || ! $this->settings->isSetUp() || MailDomain::where('name', $site->domain)->exists()) {
            return null;
        }

        return $this->enable($site->domain, $site);
    }

    /**
     * 停止为该域名提供邮件。其邮箱和已存储的邮件会保留
     * UNDO_SECONDS 秒（除非 $purgeNow），之后被彻底移除。
     */
    public function disable(MailDomain $domain, bool $purgeNow = false): void
    {
        if ($domain->status === MailDomainStatus::Deleting && ! $purgeNow) {
            return;
        }
        $domain->update(['status' => MailDomainStatus::Deleting, 'disabled_at' => now(), 'last_error' => null]);
        if ($domain->manage_dns) {
            $this->dns->remove($domain);
        }
        DeleteMailDomain::dispatch($domain, purge: $purgeNow);
    }

    /**
     * 撤销 disable()：连同其原有的一切重新为域名提供邮件。
     */
    public function restore(MailDomain $domain): bool
    {
        if ($domain->status !== MailDomainStatus::Deleting) {
            return false;
        }
        $domain->update(['status' => MailDomainStatus::Syncing, 'disabled_at' => null, 'last_error' => null]);
        SyncMailDomain::dispatch($domain);

        return true;
    }

    /**
     * 再次把域名发送给 agent（在任何更改之后）。
     */
    public function sync(MailDomain $domain): void
    {
        if ($domain->status === MailDomainStatus::Deleting) {
            return;
        }
        $domain->update(['status' => MailDomainStatus::Syncing, 'last_error' => null]);
        SyncMailDomain::dispatch($domain);
    }

    /**
     * 添加邮箱；密码在此处哈希，绝不存储。
     */
    public function createMailbox(MailDomain $domain, string $name, string $password, int $quotaMb): Mailbox
    {
        $mailbox = $domain->mailboxes()->create([
            'name' => $name,
            'password_hash' => MailPassword::hash($password),
            'quota_mb' => $quotaMb,
        ]);
        $this->sync($domain);

        return $mailbox;
    }

    /**
     * 更改邮箱；新密码会在此处哈希。返回撤销令牌。
     *
     * @param  array<string, mixed>  $values
     */
    public function updateMailbox(Mailbox $mailbox, array $values, ?string $password = null): string
    {
        $token = $this->rememberMailbox($mailbox);
        if ($password !== null && $password !== '') {
            $values['password_hash'] = MailPassword::hash($password);
        }
        $mailbox->update($values);
        $this->sync($mailbox->domain);

        return $token;
    }

    /**
     * 撤销 updateMailbox()。
     */
    public function undoMailbox(string $token): bool
    {
        $saved = Cache::pull('mail-undo:'.$token);
        $mailbox = $saved === null ? null : Mailbox::find($saved['id']);
        if ($mailbox === null) {
            return false;
        }
        $mailbox->update($saved['values']);
        $this->sync($mailbox->domain);

        return true;
    }

    /**
     * 移除邮箱。它们会立即停止；除非 restoreMailboxes() 将其恢复，
     * 其邮件会在 UNDO_SECONDS 后被删除。
     *
     * @param  list<int>  $ids
     * @return list<int> 被移除的 id 列表
     */
    public function deleteMailboxes(MailDomain $domain, array $ids): array
    {
        $mailboxes = $domain->mailboxes()->whereKey($ids)->get();
        foreach ($mailboxes as $mailbox) {
            $mailbox->delete();
            PurgeMailbox::dispatch($mailbox)->delay(now()->addSeconds(self::UNDO_SECONDS));
        }
        if ($mailboxes->isNotEmpty()) {
            $this->sync($domain);
        }

        return $mailboxes->modelKeys();
    }

    /**
     * 对所有邮件仍在的邮箱撤销 deleteMailboxes()。
     *
     * @param  list<int>  $ids
     */
    public function restoreMailboxes(MailDomain $domain, array $ids): int
    {
        $trashed = Mailbox::onlyTrashed()->where('mail_domain_id', $domain->id)->whereKey($ids)->get();
        foreach ($trashed as $mailbox) {
            $mailbox->restore();
        }
        if ($trashed->isNotEmpty()) {
            $this->sync($domain);
        }

        return $trashed->count();
    }

    /**
     * 添加或替换一个转发器（"*" 为全捕获）。
     *
     * @param  list<string>  $destinations
     */
    public function saveForwarder(MailDomain $domain, string $name, array $destinations): MailForwarder
    {
        $forwarder = $domain->forwarders()->updateOrCreate(['name' => $name], ['destinations' => array_values($destinations)]);
        $this->sync($domain);

        return $forwarder;
    }

    /**
     * 移除一个转发器；返回撤销恢复它所需的内容。
     *
     * @return array{name: string, destinations: list<string>}
     */
    public function deleteForwarder(MailForwarder $forwarder): array
    {
        $saved = ['name' => $forwarder->name, 'destinations' => array_values($forwarder->destinations)];
        $forwarder->delete();
        $this->sync($forwarder->domain);

        return $saved;
    }

    private function rememberMailbox(Mailbox $mailbox): string
    {
        $token = Str::random(24);
        Cache::put('mail-undo:'.$token, [
            'id' => $mailbox->id,
            'values' => $mailbox->only(['password_hash', 'quota_mb', 'forward_to', 'keep_copy', 'autoreply']),
        ], self::UNDO_SECONDS);

        return $token;
    }
}
