<?php

namespace App\Livewire\Mail;

use App\Enums\MailDomainStatus;
use App\Livewire\Attributes\ForCustomers;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\MailForwarder;
use App\Services\Agent\AgentClient;
use App\Services\Customers\Quotas;
use App\Services\Dns\Zones;
use App\Services\Mail\MailDns;
use App\Services\Mail\MailDomains;
use App\Services\Mail\MailPassword;
use App\Services\Mail\MailSettings;
use App\Services\Mail\MailUsage;
use App\Services\Stats\MailTraffic;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 单个邮件域：其邮箱、转发器和邮件设置，以及它需要的
 * DNS 记录。
 */
#[Layout('components.layouts.app')]
#[ForCustomers(feature: 'mail', except: ['setupServer'])]
class MailDomainShow extends Component
{
    use ChecksMailServer;

    /** 邮箱和转发器名称，采用 agent 接受的格式。 */
    private const LOCAL = '/^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/';

    public int $domainId;

    /** 当页面在其站点内显示时设置（站点 → 站点 → 电子邮件）。 */
    #[Locked]
    public ?int $siteId = null;

    #[Url(except: 'mailboxes')]
    public string $tab = 'mailboxes';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** @var list<int> */
    public array $selected = [];

    // 邮箱表单
    public bool $editingMailbox = false;

    public ?int $mailboxId = null;

    public string $mbName = '';

    public string $mbPassword = '';

    public int $mbQuota = 1024;

    public string $mbForward = '';

    public bool $mbKeepCopy = true;

    public bool $mbAutoreply = false;

    public string $mbSubject = '';

    public string $mbBody = '';

    public string $mbUntil = '';

    // 转发器表单
    public bool $editingForwarder = false;

    public ?int $forwarderId = null;

    public string $fwName = '';

    public bool $fwCatchAll = false;

    public string $fwTo = '';

    // 设置标签页
    public bool $spamFilter = true;

    public bool $manageDns = true;

    public bool $disabling = false;

    /**
     * 接收 id 而不是绑定的模型，与 SiteShow 相同：轮询一个
     * 邮件刚被关闭的域时，不能变成 404。
     */
    public function mount(int $domain, AgentClient $agent, MailSettings $settings, MailUsage $usage): void
    {
        $model = MailDomain::visibleTo(auth()->user())->findOrFail($domain);
        $this->domainId = $model->id;
        $this->fillSettings($model);
        $this->refreshServer($agent, $settings);
        if ($model->status === MailDomainStatus::Active) {
            $usage->refresh($model, onlyStale: true);
        }
    }

    /**
     * 在 agent 处理该域期间轮询。一旦其邮件被永久删除，
     * 页面就返回列表。
     */
    public function refreshStatus(): void
    {
        if ($this->domain() === null) {
            session()->flash('toast', __('Email turned off.'));
            $this->siteId !== null
                ? $this->redirectRoute('sites.mail', ['site' => $this->siteId], navigate: true)
                : $this->redirectRoute('mail.index', navigate: true);
        }
    }

    public function retry(MailDomains $domains): void
    {
        $domain = $this->domain();
        if ($domain !== null && $domain->status === MailDomainStatus::Failed) {
            $domains->sync($domain);
        }
    }

    // 邮箱

    public function openCreate(MailSettings $settings, Quotas $quotas): void
    {
        if ($refusal = $quotas->refusal($this->domain()?->site?->customer(), 'mailboxes')) {
            $this->dispatch('toast', message: $refusal);

            return;
        }
        $this->resetMailboxForm();
        $this->mbQuota = $settings->defaultQuotaMb();
        $this->mbPassword = MailPassword::generate();
        $this->editingMailbox = true;
    }

    public function openEdit(int $id): void
    {
        $mailbox = $this->domain()?->mailboxes()->find($id);
        if ($mailbox === null) {
            return;
        }
        $this->resetMailboxForm();
        $a = $mailbox->autoreply ?? [];
        $this->mailboxId = $mailbox->id;
        $this->mbName = $mailbox->name;
        $this->mbQuota = $mailbox->quota_mb;
        $this->mbForward = implode("\n", $mailbox->forward_to ?? []);
        $this->mbKeepCopy = $mailbox->keep_copy;
        $this->mbAutoreply = (bool) ($a['enabled'] ?? false);
        $this->mbSubject = (string) ($a['subject'] ?? '');
        $this->mbBody = (string) ($a['body'] ?? '');
        $this->mbUntil = (string) ($a['until'] ?? '');
        $this->editingMailbox = true;
    }

    public function generatePassword(): void
    {
        $this->mbPassword = MailPassword::generate();
    }

    public function saveMailbox(MailDomains $domains): void
    {
        $domain = $this->domain();
        if ($domain === null || $domain->status === MailDomainStatus::Deleting) {
            return;
        }
        $mailbox = $this->mailboxId === null ? null : $domain->mailboxes()->find($this->mailboxId);
        if ($this->mailboxId !== null && $mailbox === null) {
            $this->editingMailbox = false;

            return;
        }
        $this->mbName = mb_strtolower(trim($this->mbName));
        $this->mbSubject = trim($this->mbSubject);
        $this->mbBody = trim($this->mbBody);
        $address = $domain->address($mailbox->name ?? $this->mbName);

        $this->validate([
            'mbQuota' => ['required', 'integer', 'min:0', 'max:10485760'],
            'mbSubject' => ['nullable', 'string', 'max:200'],
            'mbBody' => [$this->mbAutoreply ? 'required' : 'nullable', 'string', 'max:5000'],
            'mbUntil' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ], [
            'mbBody.required' => __('Write a text for the auto-reply.'),
            'mbUntil.after_or_equal' => __('The end date must be today or later.'),
        ], [
            'mbQuota' => 'quota',
            'mbSubject' => 'subject',
            'mbBody' => __('reply text'),
            'mbUntil' => __('end date'),
        ]);
        if ($mailbox === null && ($error = $this->nameError($domain, $this->mbName)) !== null) {
            $this->addError('mbName', $error);

            return;
        }
        if (($mailbox === null || $this->mbPassword !== '') && ($weak = MailPassword::weakness($this->mbPassword, $address)) !== null) {
            $this->addError('mbPassword', $weak);

            return;
        }
        $forward = $this->addresses($this->mbForward, 'mbForward', $address);
        if ($forward === null) {
            return;
        }

        if ($mailbox === null && ($refusal = app(Quotas::class)->refusal($domain->site?->customer(), 'mailboxes'))) {
            $this->addError('mbName', $refusal);

            return;
        }
        if ($mailbox === null) {
            $created = $domains->createMailbox($domain, $this->mbName, $this->mbPassword, $this->mbQuota);
            $this->editingMailbox = false;
            $this->dispatch('toast',
                message: __(':address created.', ['address' => $address]),
                source: $this->getId(),
                undo: ['method' => 'undoCreate', 'args' => [$created->id]],
            );

            return;
        }

        $token = $domains->updateMailbox($mailbox, [
            'quota_mb' => $this->mbQuota,
            'forward_to' => $forward,
            'keep_copy' => $forward === [] || $this->mbKeepCopy,
            'autoreply' => $this->mbAutoreply || $this->mbBody !== '' ? [
                'enabled' => $this->mbAutoreply,
                'subject' => $this->mbSubject,
                'body' => $this->mbBody,
                'until' => $this->mbUntil,
            ] : null,
        ], $this->mbPassword);
        $this->editingMailbox = false;
        $this->dispatch('toast',
            message: $this->mbPassword !== '' ? __(':address updated. The new password works at once.', ['address' => $address]) : __(':address updated.', ['address' => $address]),
            source: $this->getId(),
            undo: ['method' => 'undoEdit', 'args' => [$token]],
        );
    }

    public function undoCreate(int $id, MailDomains $domains): void
    {
        $domain = $this->domain();
        if ($domain !== null) {
            $domains->deleteMailboxes($domain, [$id]);
        }
    }

    public function undoEdit(string $token, MailDomains $domains): void
    {
        $this->dispatch('toast', message: $domains->undoMailbox($token) ? __('Change undone.') : __('The change can no longer be undone.'));
    }

    public function deleteSelected(MailDomains $domains): void
    {
        $domain = $this->domain();
        if ($domain === null || $this->selected === []) {
            return;
        }
        $names = $domain->mailboxes()->whereKey($this->selected)->pluck('name');
        $ids = $domains->deleteMailboxes($domain, $this->selected);
        $this->selected = [];
        if ($ids === []) {
            return;
        }
        $this->dispatch('toast',
            message: (count($ids) === 1 ? __(':first deleted.', ['first' => $domain->address($names->first())]) : __(':ids mailbox deleted.|:ids mailboxes deleted.', ['ids' => count($ids)]))
                .' '.__('Mail is kept for :minutes minutes.', ['minutes' => intdiv(MailDomains::UNDO_SECONDS, 60)]),
            source: $this->getId(),
            undo: ['method' => 'undoDelete', 'args' => [$ids]],
        );
    }

    /**
     * @param  list<int>  $ids
     */
    public function undoDelete(array $ids, MailDomains $domains): void
    {
        $domain = $this->domain();
        if ($domain === null) {
            return;
        }
        $restored = $domains->restoreMailboxes($domain, array_map('intval', $ids));
        $this->dispatch('toast', message: $restored === count($ids) ? __('Deletion undone.') : __('Some mailboxes could not be brought back; the time may have run out.'));
    }

    // 转发器

    public function openForwarder(?int $id = null): void
    {
        $this->reset('forwarderId', 'fwName', 'fwCatchAll', 'fwTo');
        $this->resetValidation();
        $forwarder = $id === null ? null : $this->domain()?->forwarders()->find($id);
        if ($forwarder !== null) {
            $this->forwarderId = $forwarder->id;
            $this->fwName = $forwarder->isCatchAll() ? '' : $forwarder->name;
            $this->fwCatchAll = $forwarder->isCatchAll();
            $this->fwTo = implode("\n", $forwarder->destinations);
        }
        $this->editingForwarder = true;
    }

    public function saveForwarder(MailDomains $domains): void
    {
        $domain = $this->domain();
        if ($domain === null || $domain->status === MailDomainStatus::Deleting) {
            return;
        }
        $forwarder = $this->forwarderId === null ? null : $domain->forwarders()->find($this->forwarderId);
        $name = $forwarder?->name ?? ($this->fwCatchAll ? MailForwarder::CATCH_ALL : mb_strtolower(trim($this->fwName)));
        $this->fwName = $name === MailForwarder::CATCH_ALL ? '' : $name;
        if ($forwarder === null && $name !== MailForwarder::CATCH_ALL) {
            if (($error = $this->nameError($domain, $name)) !== null) {
                $this->addError('fwName', $error);

                return;
            }
        }
        if ($forwarder === null && $name === MailForwarder::CATCH_ALL && $domain->forwarders()->where('name', $name)->exists()) {
            $this->addError('fwName', __('This domain already has a catch-all forwarder; edit that one.'));

            return;
        }
        $to = $this->addresses($this->fwTo, 'fwTo', $domain->address($name));
        if ($to === null) {
            return;
        }
        if ($to === []) {
            $this->addError('fwTo', __('Write at least one address.'));

            return;
        }

        $previous = $forwarder?->destinations;
        $domains->saveForwarder($domain, $name, $to);
        $this->editingForwarder = false;
        $label = $name === MailForwarder::CATCH_ALL ? __('Catch-all forwarder') : $domain->address($name);
        $this->dispatch('toast',
            message: $forwarder === null ? __(':label added.', ['label' => $label]) : __(':label updated.', ['label' => $label]),
            source: $this->getId(),
            undo: ['method' => 'undoForwarder', 'args' => [$name, $previous]],
        );
    }

    public function deleteForwarder(int $id, MailDomains $domains): void
    {
        $forwarder = $this->domain()?->forwarders()->find($id);
        if ($forwarder === null) {
            return;
        }
        $saved = $domains->deleteForwarder($forwarder);
        $this->dispatch('toast',
            message: __(':name deleted.', ['name' => $forwarder->isCatchAll() ? __('Catch-all forwarder') : $forwarder->domain->address($forwarder->name)]),
            source: $this->getId(),
            undo: ['method' => 'undoForwarder', 'args' => [$saved['name'], $saved['destinations']]],
        );
    }

    /**
     * 将转发器恢复原状：原本不存在则删除。
     *
     * @param  list<string>|null  $destinations
     */
    public function undoForwarder(string $name, ?array $destinations, MailDomains $domains): void
    {
        $domain = $this->domain();
        if ($domain === null) {
            return;
        }
        if ($destinations === null) {
            $forwarder = $domain->forwarders()->where('name', $name)->first();
            if ($forwarder !== null) {
                $domains->deleteForwarder($forwarder);
            }
        } elseif ($name === MailForwarder::CATCH_ALL || $this->nameError($domain, $name, forwarder: true) === null) {
            $domains->saveForwarder($domain, $name, $destinations);
        }
        $this->dispatch('toast', message: __('Change undone.'));
    }

    // 设置

    public function saveSettings(MailDomains $domains): void
    {
        $domain = $this->domain();
        if ($domain === null || $domain->status === MailDomainStatus::Deleting) {
            return;
        }
        $previous = ['spam_filter' => $domain->spam_filter, 'manage_dns' => $domain->manage_dns];
        $domain->update(['spam_filter' => $this->spamFilter, 'manage_dns' => $this->manageDns]);
        $domains->sync($domain);
        $this->dispatch('toast', message: __('Mail settings saved.'), source: $this->getId(), undo: ['method' => 'undoSettings', 'args' => [$previous]]);
    }

    /**
     * @param  array{spam_filter: bool, manage_dns: bool}  $previous
     */
    public function undoSettings(array $previous, MailDomains $domains): void
    {
        $domain = $this->domain();
        if ($domain === null) {
            return;
        }
        $domain->update(['spam_filter' => (bool) $previous['spam_filter'], 'manage_dns' => (bool) $previous['manage_dns']]);
        $domains->sync($domain);
        $this->fillSettings($domain);
        $this->dispatch('toast', message: __('Change undone.'));
    }

    /**
     * 写入推荐的记录，替换掉不同的记录。
     */
    public function fixDns(MailDns $dns): void
    {
        $domain = $this->domain();
        if ($domain === null) {
            return;
        }
        $token = $dns->apply($domain, fix: true);
        if ($token === null) {
            $this->dispatch('toast', message: __('The DNS records already have the recommended values.'));

            return;
        }
        $this->dispatch('toast', message: __('DNS records for mail written.'), source: $this->getId(), undo: ['method' => 'undoDns', 'args' => [$token]]);
    }

    public function undoDns(string $token, Zones $zones): void
    {
        $this->dispatch('toast', message: $zones->undo($token) !== null ? __('DNS change undone.') : __('The change can no longer be undone.'));
    }

    public function recheckDns(MailDns $dns): void
    {
        $domain = $this->domain();
        if ($domain !== null) {
            $dns->recheck($domain);
        }
    }

    public function disable(MailDomains $domains): void
    {
        $domain = $this->domain();
        if ($domain === null) {
            return;
        }
        $domains->disable($domain);
        $this->disabling = false;
        $this->dispatch('toast',
            message: __('Email turned off for :name. Mailboxes are deleted after :undo_seconds minutes.', ['name' => $domain->name, 'undo_seconds' => intdiv(MailDomains::UNDO_SECONDS, 60)]),
            source: $this->getId(),
            undo: ['method' => 'undoDisable', 'args' => []],
        );
    }

    public function undoDisable(MailDomains $domains): void
    {
        $domain = $this->domain();
        $this->dispatch('toast', message: $domain !== null && $domains->restore($domain) ? __('Email turned on again.') : __('It can no longer be undone.'));
    }

    public function render(MailDns $dns, MailSettings $settings, MailTraffic $traffic): View
    {
        $domain = $this->domain();
        if ($domain === null) {
            // 期间已被清除；refreshStatus() 会将浏览器送回列表。
            return view('livewire.sites.gone');
        }

        $mailboxes = $domain->mailboxes()
            ->when($this->search !== '', fn ($q) => $q->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($this->search)).'%'))
            ->get()
            ->each->setRelation('domain', $domain);

        return view('livewire.mail.show', [
            'domain' => $domain,
            'mailboxes' => $mailboxes,
            'mailboxCount' => $domain->mailboxes()->count(),
            'forwarders' => $domain->forwarders()->get(),
            'records' => $this->tab === 'settings' ? $dns->check($domain) : [],
            'zone' => $this->tab === 'settings' ? $dns->zoneFor($domain) : null,
            'hostname' => $settings->hostname(),
            'webmail' => $settings->webmailUrl(),
            'quotas' => MailSettings::QUOTAS,
            'traffic' => $this->tab === 'traffic' ? $traffic->days([$domain->name]) : null,
        ])->title(__(':name · Email · Cpx', ['name' => $domain->name]));
    }

    private function domain(): ?MailDomain
    {
        return MailDomain::visibleTo(auth()->user())->with('site.systemUser.customer.package')->find($this->domainId);
    }

    private function fillSettings(MailDomain $domain): void
    {
        $this->spamFilter = $domain->spam_filter;
        $this->manageDns = $domain->manage_dns;
    }

    private function resetMailboxForm(): void
    {
        $this->reset('mailboxId', 'mbName', 'mbPassword', 'mbForward', 'mbKeepCopy', 'mbAutoreply', 'mbSubject', 'mbBody', 'mbUntil');
        $this->resetValidation();
    }

    /**
     * $name 不能作为新邮箱或转发器的原因，或 null。
     */
    public static function nameError(MailDomain $domain, string $name, bool $forwarder = false): ?string
    {
        if ($name === '') {
            return __('Write the part of the address before the @ sign.');
        }
        if (! preg_match(self::LOCAL, $name) || str_contains($name, '..')) {
            return __('Use only lowercase letters, digits, dots, hyphens and underscores; it must start and end with a letter or digit.');
        }
        $mailbox = Mailbox::withTrashed()->where('mail_domain_id', $domain->id)->where('name', $name)->first();
        if ($mailbox?->trashed()) {
            return __('This address was just deleted; it cannot be used again until its mail is deleted (:undo_seconds minutes). You can undo the deletion.', ['undo_seconds' => intdiv(MailDomains::UNDO_SECONDS, 60)]);
        }
        if ($mailbox !== null) {
            return __('This address already has a mailbox.');
        }
        if (! $forwarder && $domain->forwarders()->where('name', $name)->exists()) {
            return __('This address is used as a forwarder.');
        }

        return null;
    }

    /**
     * 解析地址列表（每行一个或以逗号分隔）。在 $field 上添加
     * 错误，并在有无效地址时返回 null。
     *
     * @return list<string>|null
     */
    private function addresses(string $text, string $field, string $self): ?array
    {
        [$list, $error] = self::parseAddresses($text, $self);
        if ($error !== null) {
            $this->addError($field, $error);
        }

        return $list;
    }

    /**
     * 面板 API 同样如此：返回列表，或 null 及原因。
     *
     * @return array{0: list<string>|null, 1: string|null}
     */
    public static function parseAddresses(string $text, string $self): array
    {
        $list = array_values(array_unique(array_filter(array_map(
            fn ($a) => mb_strtolower(trim($a)),
            preg_split('/[\s,;]+/', $text) ?: [],
        ))));
        if (count($list) > 50) {
            return [null, __('You can write 50 addresses at most.')];
        }
        foreach ($list as $a) {
            if (filter_var($a, FILTER_VALIDATE_EMAIL) === false) {
                return [null, __('":a" is not a valid email address.', ['a' => $a])];
            }
            if ($a === $self) {
                return [null, __('An address cannot forward to itself.')];
            }
        }

        return [$list, null];
    }
}
