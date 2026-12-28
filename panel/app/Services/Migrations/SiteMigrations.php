<?php

namespace App\Services\Migrations;

use App\Jobs\PullSiteMigration;
use App\Jobs\RunSiteMigration;
use App\Models\Backup;
use App\Models\BackupItem;
use App\Models\BackupRestore;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\DnsZone;
use App\Models\Site;
use App\Models\SiteMigration;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Backups\Backups;
use App\Services\Backups\Restores;
use App\Services\Customers\Quotas;
use App\Services\Databases\DatabaseServers;
use App\Services\Dns\DnsSettings;
use App\Services\Dns\Zones;
use App\Services\Dns\ZoneTemplate;
use App\Services\Mail\MailPassword;
use App\Services\Mail\MailSettings;
use App\Services\Sites\SiteDomains;
use App\Support\DnsRecords;
use App\Support\Hostnames;
use Illuminate\Support\Str;
use Throwable;

/**
 * 迁移 cPanel 账户或 Plesk 订阅。Plesk 订阅会先通过 SSH 从旧服务器复制
 * （migrate.plesk.connect 列出订阅，migrate.plesk.pull 将其复制为与 cPanel
 * 类似的归档文件）。agent 读取账户归档（migrate.inspect），并将其转换为 Cpx
 * 站点备份，每个站点一个（migrate.convert）；随后每个备份就像被删除站点的备份
 * 一样恢复，在账户下创建站点，包含其文件、数据库（用户保留密码，或获得写入站点
 * 设置的新密码）、邮箱、DNS 区域（旧服务器的记录指向这里）和证书。转换后的
 * 备份随后会被删除。
 */
class SiteMigrations
{
    /** 可迁移的内容，按恢复顺序排列。 */
    public const PARTS = ['files' => 'Files', 'databases' => 'Databases', 'mail' => 'Email', 'dns' => 'DNS', 'certificates' => 'SSL certificates'];

    public function __construct(
        private readonly AgentClient $agent,
        private readonly Restores $restores,
        private readonly Backups $backups,
    ) {}

    /**
     * 导入目录中可能是 cPanel 账户的归档文件。
     *
     * @return list<array{file: string, size: int, modified: string}>
     */
    public function files(): array
    {
        return array_values(array_map(fn ($f) => [
            'file' => (string) $f['file'],
            'size' => (int) ($f['size'] ?? 0),
            'modified' => (string) ($f['modified'] ?? ''),
        ], (array) $this->agent->call('migrate.scan', [], 60)));
    }

    /**
     * 读取导入目录中的归档（$file）或上传的文件（$upload），并保留其内容。
     * 返回迁移记录，或无法读取的原因。
     */
    public function inspect(?string $file, ?string $upload, ?User $user): SiteMigration|string
    {
        try {
            $in = (array) $this->agent->call('migrate.inspect', array_filter(['file' => $file, 'upload' => $upload]), config('cpx.agent.backup_timeout'));
        } catch (AgentException $e) {
            return $this->reason($e);
        }
        $plan = (array) ($in['plan'] ?? []);
        $plan['free_backups'] = (int) ($in['free_backups'] ?? 0);
        $plan['free_home'] = (int) ($in['free_home'] ?? 0);

        return SiteMigration::create([
            'user_id' => $user?->id,
            'source' => (string) ($plan['source'] ?? 'cpanel'),
            'file' => $file,
            'upload' => $upload !== null ? (string) ($in['source'] ?? $upload) : null,
            'name' => $file ?? (string) ($plan['user'] ?? 'cpanel').'.tar.gz',
            'size' => (int) ($plan['size'] ?? 0),
            'plan' => $plan,
        ]);
    }

    /**
     * 登录 Plesk 服务器并列出其订阅。$conn 包含 host、port、user、password
     * （为空表示使用 Cpx 的密钥）和 host_key（首次为空）。返回服务器信息，
     * 或无法连接的原因。
     *
     * @param  array{host: string, port: int, user: string, password?: string, host_key?: string}  $conn
     * @return array<string, mixed>|string
     */
    public function pleskConnect(array $conn): array|string
    {
        try {
            $server = (array) $this->agent->call('migrate.plesk.connect', array_filter($conn, fn ($v) => $v !== '' && $v !== null), 150);
        } catch (AgentException $e) {
            return $this->reason($e);
        }

        return [
            'host_key' => (string) ($server['host_key'] ?? ''),
            'fingerprint' => (string) ($server['fingerprint'] ?? ''),
            'hostname' => (string) ($server['hostname'] ?? ''),
            'version' => (string) ($server['version'] ?? ''),
            'subscriptions' => array_values(array_map(fn ($s) => [
                'id' => (int) $s['id'],
                'domain' => (string) $s['domain'],
                'user' => (string) ($s['user'] ?? ''),
                'owner' => (string) ($s['owner'] ?? ''),
                'size' => (int) ($s['size'] ?? 0),
                'domains' => (int) ($s['domains'] ?? 0),
            ], (array) ($server['subscriptions'] ?? []))),
        ];
    }

    /**
     * 开始从 Plesk 服务器复制订阅（由 PullSiteMigration 执行）。密码会加密
     * 保存，仅在复制完成前保留。返回迁移记录，或无法开始的原因。
     *
     * @param  array{host: string, port: int, user: string, password?: string, host_key: string}  $conn
     * @param  array{id: int, domain: string, user: string, size: int}  $subscription
     */
    public function pleskPull(array $conn, array $subscription, ?User $user): SiteMigration|string
    {
        if ($this->busy()) {
            return __(Backups::BUSY);
        }
        $migration = SiteMigration::create([
            'user_id' => $user?->id,
            'source' => 'plesk',
            'upload' => 'pl-'.Str::lower(Str::random(20)),
            'name' => $subscription['domain'].' · '.$conn['host'],
            'size' => (int) $subscription['size'],
            'status' => 'pulling',
            'plan' => ['source' => 'plesk', 'user' => $subscription['user'], 'main_domain' => $subscription['domain']],
            'options' => ['plesk' => [
                'host' => $conn['host'], 'port' => (int) $conn['port'], 'user' => $conn['user'], 'host_key' => $conn['host_key'],
                'subscription' => (int) $subscription['id'], 'run' => 'pull-'.Str::lower(Str::random(12)), 'key' => ($conn['password'] ?? '') === '',
            ]],
            'secrets' => ($conn['password'] ?? '') !== '' ? ['ssh_password' => $conn['password']] : null,
            'started_at' => now(),
        ]);
        PullSiteMigration::dispatch($migration);

        return $migration;
    }

    /**
     * 复制订阅并读取副本（由 PullSiteMigration 调用）：此后迁移即可等待
     * 管理员做出选择。
     */
    public function pull(SiteMigration $migration): void
    {
        $plesk = (array) ($migration->options['plesk'] ?? []);
        $password = (string) ($migration->secrets['ssh_password'] ?? '');
        try {
            $this->agent->call('migrate.plesk.pull', array_filter([
                'host' => $plesk['host'], 'port' => $plesk['port'], 'user' => $plesk['user'], 'password' => $password,
                'host_key' => $plesk['host_key'], 'subscription' => $plesk['subscription'],
                'source' => $migration->upload, 'run' => $plesk['run'],
            ], fn ($v) => $v !== ''), config('cpx.agent.server_backup_timeout'));
            $in = (array) $this->agent->call('migrate.inspect', ['source' => $migration->upload], config('cpx.agent.backup_timeout'));
        } catch (AgentException $e) {
            $migration->update(['secrets' => null]);
            $this->fail($migration, $this->reason($e));
            $this->discardArchive($migration);

            return;
        }
        $plan = (array) ($in['plan'] ?? []);
        $plan['free_backups'] = (int) ($in['free_backups'] ?? 0);
        $plan['free_home'] = (int) ($in['free_home'] ?? 0);
        $migration->update([
            'status' => SiteMigration::READY,
            'plan' => $plan,
            'size' => (int) ($plan['size'] ?? 0),
            'secrets' => null,
            'started_at' => null,
        ]);
    }

    /**
     * Cpx 用于登录 Plesk 服务器的公钥，写入其 authorized_keys
     * （与 SFTP 备份目标使用的公钥相同）。
     */
    public function publicKey(): ?string
    {
        try {
            return (string) ($this->agent->call('backup.status')['public_key'] ?? '') ?: null;
        } catch (AgentException) {
            return null;
        }
    }

    /**
     * 会阻碍迁移的事项以及不会被迁移的内容，基于本服务器的情况判断：
     * 此处已存在的域名和数据库、未安装的软件、磁盘空间。
     *
     * @return array<string, mixed>
     */
    public function review(SiteMigration $migration, ?string $account = null): array
    {
        $plan = $migration->plan;
        $account ??= $migration->account();
        $domains = app(SiteDomains::class);
        $sites = [];
        foreach ($plan['sites'] ?? [] as $s) {
            $sites[$s['domain']] = $domains->taken($s['domain']);
        }
        $systemUser = SystemUser::with('customer')->where('name', $account)->first();
        $existingDbs = Database::where('server', 'mysql')->whereIn('name', array_column($plan['databases'] ?? [], 'name'))->pluck('name')->all();
        $existingUsers = DatabaseUser::where('server', 'mysql')->whereIn('name', array_column($plan['database_users'] ?? [], 'name'))->pluck('name')->all();
        $need = (int) ($plan['unpacked'] ?? 0);

        return [
            'taken' => $sites,
            'account' => $systemUser,
            'account_valid' => preg_match(Hostnames::SYSTEM_USER_PATTERN, $account) === 1 && ! in_array($account, Hostnames::RESERVED_USERS, true),
            'existing_databases' => $existingDbs,
            'existing_users' => $existingUsers,
            'mysql' => app(DatabaseServers::class)->isInstalled('mysql'),
            'mail' => app(MailSettings::class)->isSetUp(),
            'space_ok' => ($plan['free_backups'] ?? 0) >= 2 * ($plan['size'] ?? 0) + (1 << 30) && ($plan['free_home'] ?? 0) >= $need,
            'space_needed' => 2 * ($plan['size'] ?? 0) + (1 << 30),
        ];
    }

    /**
     * 按管理员的选择开始迁移。返回无法开始的原因。
     *
     * @param  array{sites: list<string>, parts: list<string>, customer_id: ?int, account?: string}  $options
     */
    public function start(SiteMigration $migration, array $options, ?User $user): ?string
    {
        if ($migration->status !== SiteMigration::READY) {
            return __('This move has already started.');
        }
        if ($this->busy()) {
            return __(Backups::BUSY);
        }
        $name = $options['account'] ?? $migration->account();
        $review = $this->review($migration, $name);
        if (! $review['account_valid']) {
            return __(':user cannot be a system user here.', ['user' => $name]);
        }
        $sites = array_values(array_filter($options['sites'], fn ($d) => array_key_exists($d, $review['taken']) && $review['taken'][$d] === null));
        if ($sites === []) {
            return __('Choose at least one site to move.');
        }
        $customer = isset($options['customer_id']) ? Customer::find($options['customer_id']) : null;
        $account = $review['account'];
        if ($account !== null && $account->customer_id !== null && $account->customer_id !== $customer?->id) {
            return __('This system user belongs to another customer.');
        }
        $parts = array_values(array_intersect(array_keys(self::PARTS), $options['parts']));
        if (! $review['mysql']) {
            $parts = array_values(array_diff($parts, ['databases']));
        }
        if (! $review['mail']) {
            $parts = array_values(array_diff($parts, ['mail']));
        }
        $migration->update([
            'status' => 'queued',
            'options' => [...($migration->options ?? []), 'sites' => $sites, 'parts' => $parts, 'account' => $name],
            'customer_id' => $customer?->id,
            'user_id' => $user?->id ?? $migration->user_id,
            'run' => 'migrate-'.Str::lower(Str::random(12)),
            'error' => null,
        ]);
        RunSiteMigration::dispatch($migration);

        return null;
    }

    /**
     * 当前是否有迁移、备份或恢复在运行（Backups 会把迁移计入）。
     */
    public function busy(): bool
    {
        return $this->backups->busy();
    }

    /**
     * 执行迁移（由 RunSiteMigration 调用）。
     */
    public function run(SiteMigration $migration): void
    {
        $migration->update(['status' => 'converting', 'started_at' => now()]);
        $plan = $migration->plan;
        $account = $migration->account();
        $options = $migration->options;
        $dns = app(DnsSettings::class);
        app(ZoneTemplate::class)->detectAddresses();
        $key = now()->format('Ymd-His').'-mig-'.Str::lower(Str::random(6));
        try {
            $converted = (array) $this->agent->call('migrate.convert', [
                ...$migration->agentSource(),
                'key' => $key,
                'run' => $migration->run,
                'account' => $account,
                'sites' => $options['sites'],
                'parts' => $options['parts'],
                'ipv4' => $dns->ipv4(),
                'ipv6' => $dns->ipv6(),
            ], config('cpx.agent.server_backup_timeout'));
        } catch (AgentException $e) {
            $this->fail($migration, $this->reason($e));

            return;
        }
        $migration->update(['status' => 'restoring', 'backup_key' => $key]);

        // 账户及其客户。
        $systemUser = SystemUser::firstOrCreate(['name' => $account]);
        if ($migration->customer_id !== null && $systemUser->customer_id === null) {
            $systemUser->update(['customer_id' => $migration->customer_id]);
        }

        $backup = Backup::create([
            'key' => $key,
            'scope' => 'site',
            'type' => 'full',
            'trigger' => 'migration',
            'local' => true,
            'status' => 'succeeded',
            'size' => (int) ($converted['size'] ?? 0),
            'run' => $migration->run,
            'source_host' => $migration->source.':'.($plan['user'] ?? $account),
            'user_id' => $migration->user_id,
            'started_at' => $migration->started_at,
            'finished_at' => now(),
        ]);
        $secrets = (array) ($migration->secrets ?? []);
        $secrets['databases'] = array_values(array_map(fn ($p) => [
            'name' => (string) $p['name'], 'password' => (string) $p['password'], 'files' => array_values((array) ($p['files'] ?? [])),
        ], (array) ($converted['passwords'] ?? [])));
        $secrets['mailboxes'] = [];
        $results = [];
        foreach ((array) ($converted['items'] ?? []) as $i) {
            $item = $backup->items()->create([
                'name' => $i['name'],
                'size' => (int) ($i['size'] ?? 0),
                'parts' => (array) ($i['parts'] ?? []),
                'status' => 'succeeded',
            ]);
            try {
                $results[] = $this->restoreSite($migration, $item, $secrets);
            } catch (Throwable $e) {
                report($e);
                $results[] = ['domain' => $item->name, 'status' => 'failed', 'restored' => [], 'skipped' => [], 'notes' => [], 'error' => $e->getMessage()];
            }
            $migration->update(['result' => ['sites' => $results], 'secrets' => $secrets]);
        }
        // 转换后的归档不会保留：原始归档即迁移内容的副本。
        $this->backups->purge($backup);
        $failed = collect($results)->where('status', 'failed')->count();
        if ($failed === 0 && $migration->upload !== null) {
            $this->discardArchive($migration);
        }
        Quotas::forget();
        $migration->update([
            'status' => $failed === 0 ? 'succeeded' : ($failed < count($results) ? 'partial' : 'failed'),
            'result' => ['sites' => $results, 'notes' => (array) ($converted['notes'] ?? [])],
            'secrets' => $secrets,
            'finished_at' => now(),
        ]);
    }

    /**
     * 恢复一个已转换的站点：先将其描述调整为适合本服务器的形式。
     *
     * @param  array<string, mixed>  $secrets
     * @return array<string, mixed>
     */
    private function restoreSite(SiteMigration $migration, BackupItem $item, array &$secrets): array
    {
        $out = ['domain' => $item->name, 'status' => 'failed', 'restored' => [], 'skipped' => [], 'notes' => []];
        try {
            $meta = $this->restores->meta($item->load('backup'));
        } catch (AgentException $e) {
            return [...$out, 'error' => $e->reason ?: $e->getMessage()];
        }
        if ($meta === null || empty($meta['site'])) {
            return [...$out, 'error' => __('The backup could not be read.')];
        }
        $parts = $migration->options['parts'];
        $meta['account']['customer_id'] = $migration->customer_id;

        // 此处已存在的数据库和用户不会被替换。
        $existing = Database::withTrashed()->where('server', 'mysql')->whereIn('name', array_column($meta['databases'] ?? [], 'name'))->pluck('name')->all();
        foreach ($existing as $name) {
            $out['notes'][] = ['code' => 'database-exists', 'subject' => $name];
        }
        $meta['databases'] = array_values(array_filter($meta['databases'] ?? [], fn ($d) => ! in_array($d['name'], $existing, true)));
        $users = DatabaseUser::withTrashed()->where('server', 'mysql')->whereIn('name', array_column($meta['database_users'] ?? [], 'name'))->pluck('name')->all();
        foreach ($users as $name) {
            $out['notes'][] = ['code' => 'database-user-exists', 'subject' => $name];
        }
        $meta['database_users'] = array_values(array_filter($meta['database_users'] ?? [], fn ($u) => ! in_array($u['name'], $users, true)));

        // 旧密码哈希无法使用的邮箱会获得新密码。
        if (isset($meta['mail']['mailboxes'])) {
            foreach ($meta['mail']['mailboxes'] as $n => $box) {
                if (($box['password_hash'] ?? '') === '') {
                    $password = Str::password(16, symbols: false);
                    $meta['mail']['mailboxes'][$n]['password_hash'] = MailPassword::hash($password);
                    $secrets['mailboxes'][] = ['name' => $box['name'].'@'.$item->name, 'password' => $password];
                }
            }
        }

        // 区域：先放 Cpx 的初始记录（其名称服务器、本服务器的地址），
        // 再放不冲突的旧记录。
        if (in_array('dns', $parts, true) && ($meta['dns'] ?? null) !== null) {
            $meta['dns'] = [
                'zone' => $this->zoneSettings($item->name),
                'records' => $this->mergeRecords($item->name, (array) $meta['dns']['records']),
            ];
        } else {
            $meta['dns'] = null;
        }
        if (Certificate::where('name', $item->name)->exists()) {
            $parts = array_values(array_diff($parts, ['certificates']));
        }
        $item->update(['meta' => $meta]);

        $restore = BackupRestore::create([
            'backup_item_id' => $item->id,
            'domain' => $item->name,
            'parts' => array_values(array_intersect($parts, $item->restorable())),
            'status' => 'queued',
            'run' => 'restore-'.Str::lower(Str::random(12)),
            'user_id' => $migration->user_id,
            'result' => ['safety' => false, 'provision' => false],
        ]);
        $this->restores->run($restore);
        $restore->refresh();
        $site = $restore->site_id !== null ? Site::find($restore->site_id) : null;
        if ($site !== null && in_array('dns', $parts, true)) {
            foreach ((array) ($meta['migration']['zones'] ?? []) as $z) {
                $this->aliasZone($site, (string) $z['name'], (array) ($z['records'] ?? []));
            }
        }
        $result = (array) ($restore->result ?? []);

        return [
            ...$out,
            'status' => $restore->status === 'succeeded' ? 'succeeded' : 'failed',
            'site_id' => $site?->id,
            'restore_id' => $restore->id,
            'restored' => array_values((array) ($result['restored'] ?? [])),
            // 只包含管理员选中的部分：文件部分还会要求主目录和 Laravel 数据库，
            // 而大多数站点并没有。
            'skipped' => array_intersect_key((array) ($result['skipped'] ?? []), self::PARTS),
            'error' => $restore->error,
        ];
    }

    /**
     * 别名的区域（cPanel 的停放域名），除非此处已存在。
     *
     * @param  list<array<string, mixed>>  $records
     */
    private function aliasZone(Site $site, string $name, array $records): void
    {
        if (DnsZone::where('name', $name)->exists() || ! in_array($name, $site->aliases ?? [], true)) {
            return;
        }
        $zones = app(Zones::class);
        $zone = $zones->create($name, $site);
        $zones->replaceRecords($zone, $this->mergeRecords($name, $records));
    }

    /**
     * @return array<string, mixed>
     */
    private function zoneSettings(string $name): array
    {
        $dns = app(DnsSettings::class);

        return ['name' => $name, 'hostmaster' => $dns->hostmaster(), 'default_ttl' => $dns->defaultTtl(), ...$dns->soa(), 'dnssec' => false, 'dnssec_key' => null];
    }

    /**
     * 先放 Cpx 为该区域生成的初始记录，再放以面板形式表示、且与它们不冲突的
     * 旧记录（CNAME 不会与其他任何记录同名）。
     *
     * @param  list<array<string, mixed>>  $old
     * @return list<array{name: string, type: string, content: string, priority: ?int, ttl: int}>
     */
    public function mergeRecords(string $zone, array $old): array
    {
        $base = app(ZoneTemplate::class)->records($zone);
        $out = $base;
        foreach ($old as $r) {
            $type = strtoupper((string) ($r['type'] ?? ''));
            $name = DnsRecords::normalizeName((string) ($r['name'] ?? ''), $zone);
            if (! in_array($type, DnsRecords::TYPES, true) || $name === null || ($name === '@' && $type === 'NS')) {
                continue;
            }
            [$content, $error] = DnsRecords::normalizeContent($type, (string) ($r['content'] ?? ''), $zone);
            if ($error !== null) {
                continue;
            }
            $clash = collect($base)->contains(fn ($e) => $e['name'] === $name && ($e['type'] === $type || $e['type'] === 'CNAME' || $type === 'CNAME'));
            if ($clash) {
                continue;
            }
            $priority = in_array($type, DnsRecords::WITH_PRIORITY, true) && DnsRecords::isValidPriority($r['priority'] ?? null) ? (int) $r['priority'] : null;
            $ttl = min(max((int) ($r['ttl'] ?? 3600), DnsRecords::MIN_TTL), DnsRecords::MAX_TTL);
            $out[] = ['name' => $name, 'type' => $type, 'content' => $content, 'priority' => $priority, 'ttl' => $ttl];
        }

        return $out;
    }

    /**
     * agent 或恢复过程给出的一条说明，以文字表述。
     *
     * @param  array{code: string, subject?: string}  $note
     */
    public static function noteText(array $note): string
    {
        $s = ['subject' => (string) ($note['subject'] ?? '')];

        return match ($note['code']) {
            'bad-user' => __('The user name :subject cannot be a system user here.', $s),
            'bad-domain' => __(':subject is not a valid domain; it is not moved.', $s),
            'no-docroot' => __('The folder of :subject is outside the home folder; it is not moved.', $s),
            'subdomain-without-site' => __('The site that the :subject subdomain belongs to is not in the archive; it is not moved.', $s),
            'subdomain-docroot' => __('The folder of the :subject subdomain contains the site\'s folder; the subdomain is not moved and its files stay with the site.', $s),
            'bad-database' => __('The name of the :subject database cannot be used here; it is not moved.', $s),
            'postgresql' => __('The :subject PostgreSQL database is not moved in this release; transfer it separately with pg_dump.', $s),
            'bad-database-user' => __('The name of the :subject database user cannot be used here; it is not moved.', $s),
            'bad-mailbox' => __('The name of the :subject mailbox cannot be used here; it is not moved.', $s),
            'mail-without-site' => __('Mail for :subject is not moved: Cpx keeps mail only on a site\'s own domain.', $s),
            'database-exists' => __('The :subject database already exists on this server; it was not overwritten.', $s),
            'database-user-exists' => __('The :subject database user already exists on this server; it was not changed.', $s),
            'plesk-no-hosting' => __('The domain :subject has no web hosting in Plesk (forwarding or name only); it does not move.', $s),
            'alias-mail' => __('The mail of the alias :subject does not move: Cpx keeps mail only on a site\'s own domain.', $s),
            'remote-database' => __('The database :subject is on another database server; it does not move.', $s),
            'plesk-unlisted-database' => __('The database :subject is not this subscription\'s in Plesk, but the site\'s settings file (.env or wp-config.php) uses it, so it moves too.', $s),
            'plesk-missing-database' => __('The site\'s settings file names the database :subject, but it is not on the old server; it does not move.', $s),
            'plesk-read-failed' => __('Could not be read from Plesk, so this part may be incomplete: :subject', $s),
            'renamed-user' => __('The system user in Plesk is :subject; here the account opens with a short name.', $s),
            'old-path' => __(':subject names the old server\'s /var/www/vhosts/ path; correct it for the new path after the move.', $s),
            default => $note['code'].($s['subject'] !== '' ? ': '.$s['subject'] : ''),
        };
    }

    /**
     * 忘记一个已读取但尚未开始的迁移，同时删除其上传内容。
     */
    public function discard(SiteMigration $migration): void
    {
        if ($migration->isRunning()) {
            return;
        }
        if ($migration->upload !== null) {
            $this->discardArchive($migration);
        }
        $migration->delete();
    }

    private function discardArchive(SiteMigration $migration): void
    {
        try {
            $this->agent->call('migrate.discard', ['source' => $migration->upload]);
            $migration->update(['upload' => null]);
        } catch (AgentException) {
            // 遗留的上传文件会在下次上传时一并删除。
        }
    }

    /**
     * 进度日志：转换过程的，以及每个站点恢复的。
     *
     * @return list<string>
     */
    public function runs(SiteMigration $migration): array
    {
        $runs = isset($migration->options['plesk']['run']) ? [$migration->options['plesk']['run']] : [];
        if ($migration->run !== null) {
            $runs[] = $migration->run;
        }
        foreach ((array) ($migration->result['sites'] ?? []) as $s) {
            if (isset($s['restore_id']) && ($r = BackupRestore::find($s['restore_id'])) !== null) {
                $runs[] = $r->run;
            }
        }

        return $runs;
    }

    public function failRunning(SiteMigration $migration, string $why): void
    {
        if ($migration->isRunning()) {
            $this->fail($migration, $why);
        }
    }

    private function fail(SiteMigration $migration, string $why): void
    {
        $migration->update(['status' => 'failed', 'error' => $why, 'finished_at' => now()]);
    }

    private function reason(AgentException $e): string
    {
        $why = $e->reason ?: $e->getMessage();

        return match (true) {
            $e instanceof AgentUnavailableException => __('The server agent cannot be reached.'),
            str_contains($why, 'not a cPanel account') => __('This file is not a cPanel account backup. Use the .tar.gz file made by the transfer tool in WHM or by the full backup in cPanel.'),
            str_contains($why, 'upload it again') => __('The archive is no longer on the server; upload it again.'),
            str_contains($why, 'not enough free disk space to copy') => __('There is not enough free disk space to copy the subscription to this server.'),
            str_contains($why, 'not enough free disk space') => __('There is not enough free disk space to convert the archive.'),
            str_contains($why, 'could not reach') => __('The server could not be reached over SSH. Check the address, the port and the firewall.'),
            str_contains($why, 'refused the user name or password') => __('The server did not accept the user name or password.'),
            str_contains($why, 'refused Cpx\'s key') => __('The server did not accept Cpx\'s key. Add the public key to ~/.ssh/authorized_keys of the user you connect as on the old server.'),
            str_contains($why, 'host key changed') => __('The server\'s SSH key differs from the first connection. If you reinstalled the server, connect again from the start; if not, someone may be in between: do not go on.'),
            str_contains($why, 'not a Plesk server') => __('Plesk was not found on this server (/usr/local/psa is missing).'),
            str_contains($why, 'cannot use sudo') => __('This user is not root and cannot use sudo without a password. Connect as root.'),
            $e->getCode() === -32006 => __(Backups::BUSY),
            default => $why,
        };
    }
}
