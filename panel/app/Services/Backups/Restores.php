<?php

namespace App\Services\Backups;

use App\Enums\CertificateStatus;
use App\Enums\MailDomainStatus;
use App\Enums\SiteStatus;
use App\Enums\ZoneStatus;
use App\Jobs\ProvisionSite;
use App\Jobs\RestoreBackup;
use App\Jobs\SyncDnsZone;
use App\Models\Backup;
use App\Models\BackupItem;
use App\Models\BackupRestore;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\DnsZone;
use App\Models\MailDomain;
use App\Models\PanelUpdate;
use App\Models\Site;
use App\Models\SiteRedirect;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Components\Components;
use App\Services\Customers\Quotas;
use App\Services\Dns\Zones;
use App\Services\Mail\MailDomains;
use App\Services\Mail\MailSettings;
use App\Services\Sites\SiteDomains;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * 从备份归档中整体或部分还原站点：文件、数据库（连同其用户的密码）、
 * 邮件、DNS 记录和 SSL 证书。会先备份当前状态，以便还原
 * 可以撤销。已不存在的站点（被删除，或来自另一台服务器的备份）
 * 会根据归档中面板的描述重新创建。
 */
class Restores
{
    /** 各可还原部分对应的 agent 部分。 */
    private const AGENT_PARTS = [
        'files' => ['files', 'home'],
        'databases' => ['databases', 'laravel'],
        'mail' => ['mail'],
        'certificates' => ['certificates'],
    ];

    public function __construct(
        private readonly AgentClient $agent,
        private readonly Backups $backups,
    ) {}

    /**
     * 排队执行还原。无法启动时以文本返回原因。
     *
     * @param  list<string>  $parts
     */
    public function start(BackupItem $item, array $parts, bool $safety, ?User $user, bool $provision = false, bool $queue = true): BackupRestore|string
    {
        $item->loadMissing('backup', 'site.systemUser');
        if ($item->isPanel() || $item->status !== 'succeeded' || ! $item->backup->isUsable()) {
            return __('This backup cannot be restored.');
        }
        $parts = array_values(array_intersect(array_keys(Backup::RESTORE_PARTS), $parts, $item->restorable()));
        if ($parts === []) {
            return __('Choose at least one thing to restore.');
        }
        if ($this->backups->busy()) {
            return __(Backups::BUSY);
        }
        if (PanelUpdate::running()->exists()) {
            return __(Backups::UPDATING);
        }
        $site = $this->siteFor($item);
        if (($refusal = $this->refusal($user, $item, $site, $parts)) !== null) {
            return $refusal;
        }
        if (is_string($chain = $this->backups->chain($item))) {
            return $chain;
        }
        if ($site === null && $item->meta !== null && empty($item->meta['site'])) {
            return __('The site no longer exists and the backup has no definition of it; create the site first.');
        }
        $restore = BackupRestore::create([
            'backup_item_id' => $item->id,
            'site_id' => $site?->id,
            'domain' => $item->name,
            'parts' => $parts,
            'status' => 'queued',
            'run' => 'restore-'.Str::lower(Str::random(12)),
            'user_id' => $user?->id,
            // provision：站点在面板中，但不在本服务器上
            // （重建的面板）；在文件恢复之前先把它搭建起来。
            'result' => ['safety' => $safety && $site !== null && ! $provision, 'provision' => $provision],
        ]);
        if ($queue) {
            RestoreBackup::dispatch($restore);
        }

        return $restore;
    }

    /**
     * 归档要还原到的站点：其自身的站点，或该域名的站点；
     * 需要重新创建时为 null。
     */
    public function siteFor(BackupItem $item): ?Site
    {
        return $item->site ?? Site::with('systemUser')->where('domain', $item->name)->first();
    }

    /**
     * $user 不能还原 $item 这些部分的原因，或 null。客户
     * 还原自己的站点（或重建自己已被删除的站点），
     * 且限于其套餐范围内。
     *
     * @param  list<string>  $parts
     */
    public function refusal(?User $user, BackupItem $item, ?Site $site, array $parts = []): ?string
    {
        if ($site !== null && in_array($site->status, [SiteStatus::Deleting, SiteStatus::Provisioning, SiteStatus::Renaming], true)) {
            return __('The site is changing right now; try again a little later.');
        }
        if ($user === null || $user->is_admin) {
            return null;
        }
        if (! $user->allows('backups')) {
            return __('Your plan does not include backups.');
        }
        if ($site !== null) {
            $own = $user->canSeeSite($site);
        } else {
            // 其已被删除的站点会回到其自己的账号下。
            $name = $item->meta['account']['name'] ?? null;
            $account = $name !== null ? SystemUser::where('name', $name)->first() : null;
            $own = $item->customer_id === $user->customer_id && $name !== null
                && ($account !== null ? $account->customer_id === $user->customer_id : $name === $user->customer?->username);
        }
        if (! $own) {
            return __('This backup does not belong to one of your sites.');
        }
        if ($site === null && ($refusal = app(Quotas::class)->refusal($user->customer, 'sites')) !== null) {
            return $refusal;
        }
        if (in_array('mail', $parts, true) && ! $user->allows('mail')) {
            return __('Your plan does not include email.');
        }
        if (in_array('dns', $parts, true) && ! $user->allows('dns')) {
            return __('Your plan does not include DNS editing.');
        }

        return null;
    }

    /**
     * 执行还原（由 RestoreBackup 调用）。
     */
    public function run(BackupRestore $restore): void
    {
        $restore->update(['status' => 'running']);
        $item = $restore->item()->with('backup.target')->first();
        if ($item === null) {
            $this->fail($restore, __('The backup was deleted.'));

            return;
        }
        $parts = $restore->parts;
        try {
            $meta = $this->meta($item);
        } catch (AgentException $e) {
            $this->fail($restore, __('The backup could not be read: :reason', ['reason' => ($e->reason ?: $e->getMessage())]));

            return;
        }
        if ($meta === null) {
            $this->fail($restore, __('The backup could not be read.'));

            return;
        }
        $user = $restore->user_id ? User::find($restore->user_id) : null;
        try {
            $site = $this->siteFor($item);
            if ($site === null) {
                if (empty($meta['site'])) {
                    $this->fail($restore, __('The site no longer exists and the backup has no definition of it; create the site first.'));

                    return;
                }
                $site = $this->recreate($item, $meta);
                $restore->update(['site_id' => $site->id, 'recreated' => true]);
            } elseif ($restore->result['provision'] ?? false) {
                $this->provision($site);
            } elseif ($restore->result['safety'] ?? false) {
                $safety = $this->backups->takeSafety($site, $user);
                if (! $safety->isUsable()) {
                    $this->fail($restore, __('The site\'s current state could not be backed up before the restore; nothing was changed: :error', ['error' => $safety->error ?: $safety->items()->value('error')]));

                    return;
                }
                $restore->update(['safety_backup_id' => $safety->id]);
            }
            $site->loadMissing('systemUser');

            $agentParts = collect($parts)->flatMap(fn ($p) => self::AGENT_PARTS[$p] ?? [])->values()->all();
            $result = ['restored' => [], 'skipped' => []];
            if ($agentParts !== []) {
                $users = in_array('databases', $parts, true) ? $this->prepareDatabases($site, $meta) : [];
                $chain = $this->backups->chain($item);
                if (is_string($chain)) {
                    $this->fail($restore, $chain);

                    return;
                }
                $app = $site->laravelApp;
                $result = (array) $this->agent->call('backup.restore', [
                    'run' => $restore->run,
                    'chain' => array_map(fn (BackupItem $i) => $this->backups->chainRef($i), $chain),
                    'passphrase' => (string) ($item->backup->passphrase ?? ''),
                    'parts' => $agentParts,
                    'site' => ['domain' => $site->domain, 'user' => $site->systemUser->name],
                    'databases' => collect($meta['databases'] ?? [])->map(fn ($d) => ['server' => $d['server'], 'name' => $d['name']])->values()->all(),
                    'database_users' => $users,
                    'laravel' => $app !== null ? [$app->agentApp()] : [],
                ], config('cpx.agent.server_backup_timeout'));
                $this->cacheFetched($chain);
            }
            if (in_array('mail', $parts, true)) {
                $this->restoreMail($site, $meta);
            }
            if (in_array('dns', $parts, true)) {
                $this->restoreDns($site, $meta);
            }
            if (in_array('certificates', $parts, true)) {
                $this->restoreCertificates($site, $meta, (array) ($result['skipped'] ?? []));
            }
            if ($restore->recreated || ($restore->result['provision'] ?? false) || in_array('certificates', $parts, true)) {
                ProvisionSite::dispatchSync($site->fresh());
            }
        } catch (AgentException $e) {
            $this->fail($restore, $e instanceof AgentUnavailableException ? __('The server agent could not be reached.') : ($e->getCode() === -32006 ? __(Backups::BUSY) : ($e->reason ?: $e->getMessage())));

            return;
        } catch (Throwable $e) {
            report($e);
            $this->fail($restore, $e->getMessage());

            return;
        }
        Quotas::forget();
        $restore->update([
            'status' => 'succeeded',
            'result' => [...($restore->result ?? []), 'restored' => $result['restored'] ?? [], 'skipped' => (array) ($result['skipped'] ?? [])],
            'finished_at' => now(),
        ]);
    }

    /**
     * 面板在归档中对站点的描述。在目标上找到的备份
     * 会在首次使用时读取。
     *
     * @return array<string, mixed>|null
     */
    public function meta(BackupItem $item): ?array
    {
        if ($item->meta !== null) {
            return $item->meta;
        }
        if (! $item->backup->onServer() && ($why = $this->backups->fetch($item->backup, $item->name)) !== null) {
            throw AgentException::rpcError('backup.fetch', -32000, $why);
        }
        $json = '';
        $offset = 0;
        do {
            $chunk = (array) $this->agent->call('backup.member.read', ['key' => $item->backup->key, 'name' => $item->name, 'member' => 'site.json', 'offset' => $offset], 60);
            $json .= base64_decode((string) ($chunk['data'] ?? ''));
            $offset = (int) ($chunk['offset'] ?? 0);
        } while ($offset < (int) ($chunk['size'] ?? 0) && ($chunk['data'] ?? '') !== '');
        $meta = json_decode($json, true);
        $item->update(['meta' => is_array($meta) ? $meta : ['version' => 1]]);

        return $item->meta;
    }

    /**
     * 撤销：把还原前所做的备份放回，还原相同的部分，
     * 不再另做安全备份。
     */
    public function undo(BackupRestore $restore, ?User $user): BackupRestore|string
    {
        $safety = $restore->safetyBackup?->items()->first();
        if ($safety === null || $restore->status !== 'succeeded') {
            return __('This restore cannot be undone.');
        }

        return $this->start($safety, $restore->parts, false, $user);
    }

    /**
     * 根据归档的描述重新创建已删除的站点：其账号（以及其客户，
     * 若客户仍存在）、服务器上的站点（在证书恢复之前不启用 HTTPS），
     * 以及其数据库和 DNS 区域在面板中的位置。
     *
     * @param  array<string, mixed>  $meta
     */
    private function recreate(BackupItem $item, array $meta): Site
    {
        $s = $meta['site'];
        $accountName = (string) ($meta['account']['name'] ?? '');
        $customerId = $meta['account']['customer_id'] ?? $item->customer_id;
        $customer = $customerId ? Customer::find($customerId) : null;
        $versions = array_values((array) ($this->agent->call('php.versions') ?? []));
        $php = in_array($s['php_version'] ?? null, $versions, true) ? $s['php_version'] : (end($versions) ?: ($s['php_version'] ?? '8.4'));
        $stack = ($s['web_server'] ?? Site::NGINX) === Site::APACHE && app(Components::class)->isInstalled('apache') ? Site::APACHE : Site::NGINX;

        $site = DB::transaction(function () use ($s, $accountName, $customer, $php, $stack) {
            $account = SystemUser::firstOrCreate(['name' => $accountName]);
            if ($account->customer_id === null && $customer !== null) {
                $account->update(['customer_id' => $customer->id]);
            }

            $domains = app(SiteDomains::class);
            $site = $account->sites()->create([
                'domain' => $s['domain'],
                'aliases' => array_values(array_filter($s['aliases'] ?? [], fn ($a) => is_string($a) && $domains->taken($a) === null)),
                'php_version' => $php,
                'web_server' => $stack,
                'web_root' => $s['web_root'] ?? null,
                'https_redirect' => (bool) ($s['https_redirect'] ?? true),
                'preferred_host' => in_array($s['preferred_host'] ?? null, Site::PREFERRED, true) ? $s['preferred_host'] : Site::PREFER_NONE,
                'error_pages' => array_intersect_key((array) ($s['error_pages'] ?? []), ['403' => 1, '404' => 1, '50x' => 1]) ?: null,
                'nginx_directives' => $s['nginx_directives'] ?? null,
                'apache_directives' => $s['apache_directives'] ?? null,
                'status' => SiteStatus::Provisioning,
            ]);
            // 期间被其他站点占用的名称则留给其他站点。
            foreach ($s['subdomains'] ?? [] as $sub) {
                if ($domains->taken($sub['name']) === null && SiteDomains::rootProblem((string) $sub['web_root']) === null) {
                    $site->subdomains()->create(['name' => $sub['name'], 'web_root' => $sub['web_root']]);
                }
            }
            foreach ($s['redirects'] ?? [] as $r) {
                if ($r['kind'] !== SiteRedirect::DOMAIN || $domains->taken($r['source']) === null) {
                    $site->redirects()->create($r);
                }
            }

            return $site;
        });
        $this->provision($site->load('systemUser'));
        // 其 DNS 区域与任何新站点相同，除非 DNS 来自备份。
        if (! in_array('dns', $item->restorable(), true)) {
            app(Zones::class)->forSite($site);
        }

        return $site;
    }

    /**
     * 在服务器上搭建站点（其账号、目录和 Web 服务器配置），
     * 但不启用 HTTPS：在还原把证书放回之前，其证书可能
     * 不在这台服务器上。
     */
    private function provision(Site $site): void
    {
        $spec = $site->agentSpec();
        unset($spec['tls']);
        try {
            $result = $this->agent->call('site.apply', $spec, config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $site->update(['status' => SiteStatus::Failed, 'last_error' => $e->getMessage()]);
            throw $e;
        }
        $site->systemUser->update(['uid' => $result['uid'] ?? null, 'home' => $result['home'] ?? null]);
        $site->update(['status' => SiteStatus::Active, 'document_root' => $result['document_root'] ?? null, 'last_error' => null, 'provisioned_at' => $site->provisioned_at ?? now()]);
    }

    /**
     * 确保面板列出归档中的数据库及其用户（保持原样，连同其授权），
     * 并以 agent 还原它们的形式返回这些用户。
     *
     * @param  array<string, mixed>  $meta
     * @return list<array<string, mixed>>
     */
    private function prepareDatabases(Site $site, array $meta): array
    {
        $account = $site->systemUser;
        foreach ($meta['databases'] ?? [] as $d) {
            $database = Database::withTrashed()->where('server', $d['server'])->where('name', $d['name'])->first();
            if ($database === null) {
                Database::create(['server' => $d['server'], 'name' => $d['name'], 'system_user_id' => $account->id, 'site_id' => $site->id]);
            } elseif ($database->trashed()) {
                $database->restore();
                $database->update(['site_id' => $site->id, 'system_user_id' => $account->id]);
            }
        }
        $out = [];
        foreach ($meta['database_users'] ?? [] as $u) {
            $user = DatabaseUser::withTrashed()->where('server', $u['server'])->where('name', $u['name'])->first();
            if ($user === null) {
                $user = DatabaseUser::create(['server' => $u['server'], 'name' => $u['name'], 'system_user_id' => $account->id, 'hosts' => array_values($u['hosts'] ?? [])]);
            } elseif ($user->trashed()) {
                $user->restore();
            }
            foreach ($u['grants'] ?? [] as $g) {
                $database = Database::where('server', $u['server'])->where('name', $g['database'])->first();
                if ($database !== null && ! $user->databases()->whereKey($database->id)->exists()) {
                    $user->databases()->attach($database->id, ['access' => $g['access']]);
                }
            }
            $closed = (bool) $account->customer?->isSuspended();
            $out[] = [
                'server' => $user->server,
                'name' => $user->name,
                'hosts' => $closed ? [] : array_values($user->hosts ?? []),
                'grants' => $closed ? [] : $user->databases()->get()->map(fn (Database $d) => ['database' => $d->name, 'access' => $d->pivot->access])->values()->all(),
            ];
        }
        Quotas::forget();

        return $out;
    }

    /**
     * 邮箱（连同其密码）、转发器和设置保持原样；备份之后新建的
     * 邮箱会保留。存储的邮件本身已由 agent 放回。
     *
     * @param  array<string, mixed>  $meta
     */
    private function restoreMail(Site $site, array $meta): void
    {
        $m = $meta['mail'] ?? null;
        if ($m === null || ! app(MailSettings::class)->isSetUp()) {
            return;
        }
        $mail = app(MailDomains::class);
        $domain = MailDomain::where('name', $site->domain)->first();
        if ($domain === null) {
            $domain = MailDomain::create(['name' => $site->domain, 'site_id' => $site->id, 'status' => MailDomainStatus::Syncing]);
        } elseif ($domain->status === MailDomainStatus::Deleting) {
            $domain->update(['status' => MailDomainStatus::Syncing, 'disabled_at' => null]);
        }
        DB::transaction(function () use ($domain, $m, $site) {
            $domain->update(['site_id' => $site->id, 'spam_filter' => (bool) ($m['spam_filter'] ?? true), 'manage_dns' => (bool) ($m['manage_dns'] ?? true)]);
            foreach ($m['mailboxes'] ?? [] as $box) {
                $domain->mailboxes()->updateOrCreate(['name' => $box['name']], [
                    'password_hash' => $box['password_hash'],
                    'quota_mb' => $box['quota_mb'],
                    'forward_to' => $box['forward_to'] ?? null,
                    'keep_copy' => (bool) ($box['keep_copy'] ?? true),
                    'autoreply' => $box['autoreply'] ?? null,
                ]);
            }
            foreach ($m['forwarders'] ?? [] as $f) {
                $domain->forwarders()->updateOrCreate(['name' => $f['name']], ['destinations' => $f['destinations']]);
            }
        });
        $mail->sync($domain->fresh());
    }

    /**
     * 区域的记录保持原样（其设置也是）；已被删除的区域会
     * 重新创建。
     *
     * @param  array<string, mixed>  $meta
     */
    private function restoreDns(Site $site, array $meta): void
    {
        $dns = $meta['dns'] ?? null;
        if ($dns === null) {
            return;
        }
        $records = array_map(fn ($r) => array_intersect_key($r, array_flip(['name', 'type', 'content', 'priority', 'ttl'])), $dns['records'] ?? []);
        $zone = DnsZone::where('name', $dns['zone']['name'])->first();
        if ($zone !== null) {
            app(Zones::class)->replaceRecords($zone, $records);
            $zone->update(['site_id' => $zone->site_id ?? $site->id]);

            return;
        }
        $zone = DB::transaction(function () use ($dns, $site, $records) {
            $zone = DnsZone::create([
                ...array_intersect_key($dns['zone'], array_flip(['name', 'hostmaster', 'default_ttl', 'refresh', 'retry', 'expire', 'minimum', 'dnssec', 'dnssec_key'])),
                'site_id' => $site->id,
                'status' => ZoneStatus::Syncing,
            ]);
            $zone->records()->createMany($records);

            return $zone;
        });
        SyncDnsZone::dispatch($zone);
    }

    /**
     * 列出 agent 已放回的证书（已删除站点的证书在面板中也已
     * 消失），并使用当前启用的证书提供 HTTPS。
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $skipped
     */
    private function restoreCertificates(Site $site, array $meta, array $skipped): void
    {
        if (isset($skipped['certificates'])) {
            return;
        }
        $use = null;
        foreach ($meta['certificates'] ?? [] as $c) {
            if (isset($skipped['certificate:'.$c['name']])) {
                continue;
            }
            $cert = Certificate::firstOrNew(['name' => $c['name']]);
            if (! $cert->exists) {
                $cert->fill([
                    ...array_intersect_key($c, array_flip(['kind', 'source', 'domains', 'challenge', 'issuer', 'serial', 'fingerprint', 'auto_renew'])),
                    'site_id' => $site->id,
                    'not_before' => isset($c['not_before']) ? Carbon::parse($c['not_before']) : null,
                    'not_after' => isset($c['not_after']) ? Carbon::parse($c['not_after']) : null,
                    'status' => CertificateStatus::Active,
                    'issued_at' => isset($c['not_before']) ? Carbon::parse($c['not_before']) : now(),
                ])->save();
            }
            if ($c['in_use'] ?? false) {
                $use = $cert;
            }
        }
        if ($use !== null && $site->certificate_id === null) {
            $site->update(['certificate_id' => $use->id]);
        }
    }

    /**
     * agent 为还原任务从目标取回的归档会在此服务器上保留一段
     * 时间，之后移除。
     *
     * @param  list<BackupItem>  $chain
     */
    private function cacheFetched(array $chain): void
    {
        foreach ($chain as $i) {
            if (! $i->backup->local) {
                $i->backup->update(['cached_at' => now()]);
            }
        }
    }

    private function fail(BackupRestore $restore, string $why): void
    {
        $restore->update(['status' => 'failed', 'error' => $why, 'finished_at' => now()]);
    }
}
