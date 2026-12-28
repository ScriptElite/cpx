<?php

namespace App\Services\Components;

use App\Jobs\RunComponentOperation;
use App\Models\ComponentOperation;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\LaravelApp;
use App\Models\Mailbox;
use App\Models\PanelUpdate;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Backups\Backups;
use App\Services\Databases\DatabaseServers;
use App\Services\Mail\MailSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 可选服务器软件（Software）：可安装的软件、已安装的软件及其使用者。
 * 由 agent 执行安装、更新和卸载；面板补充只有它自己知道的组件使用者
 * （使用 Apache 或某个 PHP 版本的站点、数据库、使用 Redis 的 Laravel 应用），
 * 并拒绝卸载正在使用中的组件。
 *
 * Cpx 自身的 Nginx、PHP 和 PostgreSQL 是独立的（cpx-web、
 * cpx-postgresql），从不在此列出。
 */
class Components
{
    public const TABS = [
        'web' => 'Web server',
        'databases' => 'Database servers',
        'other' => 'Other components',
        // Ubuntu 自带的软件包（SystemPackages）。
        'packages' => 'System updates',
    ];

    /** agent 提供的 PHP 版本和 Node.js 版本线。 */
    public const PHP_VERSIONS = ['8.6', '8.5', '8.4', '8.3', '8.2', '8.1'];

    public const NODE_LINES = ['26', '24', '22'];

    /** 提供长期支持（LTS）的 Node.js 版本线。 */
    public const NODE_LTS = ['22', '24'];

    /** id => [名称, 描述, 选项卡, 分组] */
    private const CATALOG = [
        'nginx' => ['Nginx', 'Stands in front of all sites and serves static files', 'web', 'Web server'],
        'apache' => ['Apache', 'For sites that use .htaccess; runs behind Nginx', 'web', 'Web server'],
        'mysql' => ['MySQL', 'Default database server', 'databases', null],
        'mariadb' => ['MariaDB', 'MySQL-compatible alternative', 'databases', null],
        'postgresql' => ['PostgreSQL', 'Can be installed alongside MySQL; for Laravel and Django', 'databases', null],
        'redis' => ['Redis', 'Cache, sessions and queues for sites and Laravel applications; a separate instance for each site', 'other', 'Cache and queue'],
        'memcached' => ['Memcached', 'Simple object cache, with the PHP extension', 'other', 'Cache and queue'],
        'supervisor' => ['Supervisor', 'Keeps your own processes running (Laravel workers run with systemd)', 'other', 'Cache and queue'],
        'composer' => ['Composer', 'PHP package manager', 'other', 'Runtimes'],
        'python' => ['Python 3', 'pip, venv and build headers', 'other', 'Runtimes'],
        'roundcube' => ['Roundcube', 'Default webmail, system package', 'other', 'Email'],
        'snappymail' => ['SnappyMail', 'Light and fast webmail, GitHub release', 'other', 'Email'],
        'fail2ban' => ['Fail2ban', 'Blocks brute-force attacks on SSH and mail sign-ins', 'other', 'Security'],
        'modsecurity' => ['ModSecurity', 'Web application firewall (OWASP CRS rules)', 'other', 'Security'],
        'clamav' => ['ClamAV', 'Virus scanning for incoming and outgoing mail', 'other', 'Security'],
    ];

    /** @var array<string, array<string, mixed>>|null 按 id 索引的 component.list */
    private ?array $list = null;

    private ?string $checkedAt = null;

    /** 当 agent 正在升级 Ubuntu 的软件包时设置。 */
    private ?string $packagesBusy = null;

    /** 远程软件目录（仅用于调优内置条目的显示，不再执行远程脚本）。 */
    private ?RemoteCatalog $remote = null;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly DatabaseServers $databases,
        private readonly MailSettings $mail,
    ) {}

    /**
     * 远程软件目录，每个请求解析一次。仅用于隐藏或重命名内置条目；
     * 不再提供执行远程脚本的自定义软件功能。
     */
    private function remote(): RemoteCatalog
    {
        return $this->remote ??= app(RemoteCatalog::class);
    }

    /**
     * agent 所知的每个组件，按 id 索引；无法连接 agent 时为 null。
     * 提供 $error 时会设置原因。
     *
     * @return array<string, array<string, mixed>>|null
     */
    public function statuses(?string &$error = null): ?array
    {
        if ($this->list !== null) {
            return $this->list;
        }
        try {
            $list = (array) $this->agent->call('component.list', [], 60);
        } catch (AgentException $e) {
            $error = $e instanceof AgentUnavailableException ? null : $e->reason;

            return null;
        }
        $this->checkedAt = $list['checked_at'] ?? null;
        $this->packagesBusy = $list['packages_busy'] ?? null;
        $this->list = [];
        foreach ($list['components'] ?? [] as $c) {
            $this->list[$c['id']] = $c;
        }
        $installed = array_keys(array_filter($this->list, fn ($c) => $c['installed'] ?? false));
        sort($installed);
        if ($installed !== $this->installed()) {
            Setting::put('components.installed', $installed);
        }
        $this->settleAll();

        return $this->list;
    }

    /**
     * 关闭任务已消失的操作：worker 在等待 agent 时重启或被
     * 杀掉（例如某个软件包升级恰好重启了它的安装进程），就永远不会
     * 记录结果。agent 已不再处理它们，因此以它们的运行日志为准。
     */
    private function settleAll(): void
    {
        foreach (ComponentOperation::running()->get() as $op) {
            $busy = match ($op->component) {
                SystemPackages::COMPONENT => $this->packagesBusy,
                default => $this->list[$op->component]['busy'] ?? null,
            };
            if ($busy !== null) {
                continue;
            }
            // 任务在调用 agent 之前才设为 "running"，而排队的任务
            // 可能在一个耗时任务后面等待。
            $since = $op->status === 'running' ? now()->subMinutes(2) : now()->subHour();
            if ($op->updated_at !== null && $op->updated_at->gt($since)) {
                continue;
            }
            $this->settle($op, __('The operation was interrupted.'));
        }
    }

    /**
     * 根据运行日志的最后一行记录操作结果：
     * "✓" 表示成功，"✗" 表示失败并附带该原因；两者都没有则以 $reason
     * 判定为失败。无法连接 agent 时返回 false。
     */
    public function settle(ComponentOperation $op, string $reason): bool
    {
        try {
            $chunk = (array) $this->agent->call('component.run.read', ['run' => $op->run, 'offset' => 0]);
            $size = (int) ($chunk['size'] ?? 0);
            if ((int) ($chunk['offset'] ?? 0) < $size) {
                $chunk = (array) $this->agent->call('component.run.read', ['run' => $op->run, 'offset' => max(0, $size - 4096)]);
            }
        } catch (AgentException) {
            return false;
        }
        $lines = preg_split('/\R/', trim((string) ($chunk['data'] ?? '')));
        $last = (string) end($lines);
        if (str_starts_with($last, '✓')) {
            $op->update(['status' => 'succeeded', 'error' => null, 'finished_at' => now()]);
        } else {
            $error = str_starts_with($last, '✗') ? trim(Str::after($last, '✗')) : $reason;
            $op->update(['status' => 'failed', 'error' => $error, 'finished_at' => now()]);
        }
        $this->recorded($op);

        return true;
    }

    /**
     * 操作完成后同步其他页面所读取的数据：
     * 在此安装数据库服务器也算作数据库环境的搭建。
     */
    public function recorded(ComponentOperation $op): void
    {
        if ($op->component === SystemPackages::COMPONENT) {
            // Overview 会重新计数；升级过的数据库服务器
            // 已由 agent 检查。
            Cache::forget(SystemPackages::SUMMARY_KEY);
            $this->databases->status();

            return;
        }
        if (! in_array($op->component, ['mysql', 'mariadb', 'postgresql'], true)) {
            return;
        }
        $this->databases->status();
        if ($this->databases->products() !== [] && ($this->databases->setup()['state'] ?? null) !== 'installing') {
            $this->databases->saveSetup(['state' => 'ready', 'step' => null, 'error' => null, 'setup_at' => $this->databases->setup()['setup_at'] ?? now()->toIso8601String()]);
        }
    }

    /**
     * 最近一次检查软件包列表更新的时间。
     */
    public function checkedAt(): ?string
    {
        return $this->checkedAt;
    }

    /**
     * 新站点使用的 Web 服务器组合：nginx，或在 Apache 已安装时
     * 使用 apache。
     */
    public function defaultStack(): string
    {
        $stack = Setting::get('web.default_stack', Site::NGINX);

        return $stack === Site::APACHE && $this->isInstalled('apache') ? Site::APACHE : Site::NGINX;
    }

    /**
     * statuses() 最近一次看到的已安装组件。
     *
     * @return list<string>
     */
    public function installed(): array
    {
        return Setting::get('components.installed', []);
    }

    public function isInstalled(string $id): bool
    {
        return in_array($id, $this->installed(), true);
    }

    /**
     * 某个选项卡的各行：按组件分组，并附上页面为每个组件显示的内容。
     * 无法连接 agent 时为 null。
     *
     * @return array<string, list<array<string, mixed>>>|null group => rows
     */
    public function rows(string $tab, ?string &$error = null): ?array
    {
        $statuses = $this->statuses($error);
        if ($statuses === null) {
            return null;
        }
        $running = ComponentOperation::running()->latest('id')->get()->keyBy('component');
        $groups = [];
        foreach ($this->ids() as $id) {
            [$name, , $inTab, $group] = $this->meta($id);
            if ($inTab !== $tab) {
                continue;
            }
            $groups[$group ?? ''][] = $this->row($id, $statuses[$id] ?? null, $running->get($id), $statuses);
        }

        return $groups;
    }

    /**
     * 按页面列出的顺序排列的 id。
     *
     * @return list<string>
     */
    public function ids(): array
    {
        $ids = ['nginx', 'apache'];
        foreach (self::PHP_VERSIONS as $v) {
            $ids[] = 'php'.$v;
        }
        array_push($ids, 'mysql', 'mariadb', 'postgresql', 'redis', 'memcached', 'supervisor');
        foreach (self::NODE_LINES as $line) {
            $ids[] = 'node'.$line;
        }

        $all = [...$ids, 'composer', 'python', 'roundcube', 'snappymail', 'fail2ban', 'modsecurity', 'clamav'];
        // 远程目录可能会从页面中移除条目。
        $hidden = $this->remote()->load()['hidden'];

        return array_values(array_filter($all, fn (string $id) => ! in_array($id, $hidden, true)));
    }

    /**
     * 组件的 [名称, 描述, 选项卡, 分组]。
     *
     * @return array{0: string, 1: string, 2: string, 3: ?string}
     */
    public function meta(string $id): array
    {
        // 远程目录优先：它无需发布新版本即可重命名和重新分组。
        $remote = $this->remote()->load()['meta'][$id] ?? null;
        if ($remote !== null) {
            return $remote;
        }
        if (preg_match('/^php(\d\.\d)$/', $id, $m)) {
            // 列在 Services → PHP versions 中。
            return ['PHP '.$m[1], __('PHP-FPM and common extensions (mysql, pgsql, intl, gd, redis...)'), 'php', null];
        }
        if (preg_match('/^node(\d+)$/', $id, $m)) {
            $lts = in_array($m[1], self::NODE_LTS, true);

            return ['Node.js '.$m[1].($lts ? ' LTS' : ''), $lts ? __('Vite builds and Node applications') : __('The newest release line'), 'other', __('Runtimes')];
        }

        return self::CATALOG[$id] ?? [$id, '', 'other', null];
    }

    public function name(string $id): string
    {
        return $this->meta($id)[0];
    }

    /**
     * 操作进度窗口中对它的称呼。
     */
    public function operationName(ComponentOperation $operation): string
    {
        if ($operation->component === SystemPackages::COMPONENT) {
            $count = count($operation->packages ?? []);

            return $count === 1 ? $operation->packages[0] : ($count > 1 ? trans_choice(':count system package|:count system packages', $count) : __('System packages'));
        }
        $name = $this->name($operation->component);

        if ($operation->detail && ! str_starts_with($operation->action, 'ext-')) {
            // 数据库服务器选定的版本、升级到的版本，
            // 或升级所保留的旧版本。
            return self::releaseName($operation->component, $operation->detail);
        }

        return $operation->detail ? __(':name · :detail extension', ['name' => $name, 'detail' => $operation->detail]) : $name;
    }

    /**
     * 现在无法开始任何安装、更新或卸载的原因：同一时间只能运行
     * 一个操作（附带其 id 用于进度显示）、数据库服务器搭建或 Cpx 更新。
     * 没有任何运行时为 null。
     *
     * @return array{text: string, operation: ?int}|null
     */
    public function blocker(): ?array
    {
        $wait = __('No other install, update or removal can start until it finishes.');
        $running = ComponentOperation::running()->latest('id')->first();
        if ($running !== null) {
            $name = $this->operationName($running);
            $doing = match ($running->action) {
                'update', 'packages' => __(':name is being updated.', ['name' => $name]),
                'upgrade' => __('Upgrading to :name.', ['name' => $name]),
                'remove', 'ext-remove', 'remove-old' => __(':name is being removed.', ['name' => $name]),
                default => __(':name is being installed.', ['name' => $name]),
            };

            return ['text' => $doing.' '.__('Started :since.', ['since' => $running->created_at->diffForHumans()]).' '.$wait, 'operation' => $running->id];
        }
        if ($this->databaseSetupRunning()) {
            return ['text' => __('A database server is being installed.').' '.$wait, 'operation' => null];
        }
        if (PanelUpdate::running()->exists()) {
            return ['text' => __('Cpx is being updated.').' '.$wait, 'operation' => null];
        }

        return null;
    }

    /**
     * 由 agent 自行安装和卸载的组件（其他的属于另一套搭建，例如
     * 邮件服务器的 webmail）。
     */
    public function operable(string $id): bool
    {
        return in_array($id, $this->ids(), true) && ! in_array($id, ['roundcube', 'snappymail'], true);
    }

    /**
     * 面板所知的使用某组件的内容：使用 Apache 或某个 PHP 版本的站点、
     * 数据库、Laravel 应用。
     *
     * @return list<string>
     */
    public function users(string $id): array
    {
        if (preg_match('/^php(\d\.\d)$/', $id, $m)) {
            return Site::where('php_version', $m[1])->orderBy('domain')->pluck('domain')->all();
        }
        if (preg_match('/^node(\d+)$/', $id, $m)) {
            // 构建使用默认版本线；仅当它是唯一一条时才会保留。
            $status = $this->statuses()[$id] ?? [];
            $others = collect($this->statuses() ?? [])->filter(fn ($c, $k) => str_starts_with($k, 'node') && $k !== $id && ($c['installed'] ?? false));
            if (! ($status['default'] ?? false) || $others->isNotEmpty()) {
                return [];
            }

            return $this->laravelSites(LaravelApp::where('frontend', true));
        }

        return match ($id) {
            'apache' => Site::where('web_server', Site::APACHE)->orderBy('domain')->pluck('domain')->all(),
            'mysql', 'mariadb' => $this->databaseUsers(DatabaseServers::MYSQL, $id),
            'postgresql' => $this->databaseUsers(DatabaseServers::POSTGRESQL, $id),
            'redis' => Site::whereNotNull('redis_port')->orderBy('domain')->pluck('domain')->all(),
            'composer' => $this->laravelSites(LaravelApp::query()),
            default => [],
        };
    }

    /**
     * 组件无法卸载的原因，可以卸载时为 null。
     *
     * @param  array<string, mixed>|null  $status
     */
    public function removalRefusal(string $id, ?array $status = null): ?string
    {
        $status ??= $this->statuses()[$id] ?? [];
        if ($status['required'] ?? null) {
            return __('Required. Cpx uses Nginx for all sites.');
        }
        if ($kept = $status['kept'] ?? null) {
            return __(':name left by the upgrade must be removed first.', ['name' => self::releaseName($id, (string) $kept['from'])]);
        }
        $used = array_values(array_unique([...$this->users($id), ...($status['used_by'] ?? [])]));
        if ($used === []) {
            return null;
        }
        $list = count($used) > 2 ? __(':used and :used2 other|:used and :used2 others', ['used' => implode(', ', array_slice($used, 0, 2)), 'used2' => (count($used) - 2)]) : implode(', ', $used);
        $hint = match (true) {
            $id === 'apache' => __('First move these sites to Nginx + PHP-FPM on the PHP & Web Server page.'),
            str_starts_with($id, 'php') => __('First move these sites to another PHP version.'),
            in_array($id, ['mysql', 'mariadb', 'postgresql'], true) => __('First delete the databases and their users.'),
            $id === 'redis' => __('First remove the applications\' Redis connection.'),
            $id === 'composer' => __('Needed for Laravel deployments.'),
            str_starts_with($id, 'node') => __('Laravel builds use this version; install another Node.js version first.'),
            $id === 'supervisor' => __('Supervisor has programs defined.'),
            default => '',
        };

        return trim(__('In use: :list. :hint', ['list' => $list, 'hint' => $hint]));
    }

    /**
     * 在后台开始安装、更新或卸载一个组件；对于数据库服务器，
     * 还包括将其升级到更新的主版本（$version，即所提供的版本），
     * 以及移除升级所保留的旧版本。返回该操作，或
     * 无法启动的原因。
     */
    public function start(string $id, string $action, ?User $user, ?string $version = null): ComponentOperation|string
    {
        $database = in_array($id, ['mysql', 'mariadb', 'postgresql'], true);
        if (! $this->operable($id) || ! in_array($action, ['install', 'update', 'remove', ...($database ? ['upgrade', 'remove-old'] : [])], true)) {
            return __('This component cannot be managed here.');
        }
        // 先读取：它也会关闭任务已消失的操作。
        $statuses = $this->statuses($error);
        if (ComponentOperation::running()->exists() || $this->databaseSetupRunning()) {
            return __('Another installation is running. Try again when it finishes.');
        }
        if (PanelUpdate::running()->exists()) {
            return __('Cpx is updating. Try again when it finishes.');
        }
        if ($statuses === null) {
            return $error ? __('The server agent returned an error: :error', ['error' => $error]) : __('The server agent cannot be reached.');
        }
        $status = $statuses[$id] ?? null;
        if ($status === null) {
            return __('This server\'s agent does not know this component.');
        }
        if ($action === 'remove' && ($refusal = $this->removalRefusal($id, $status)) !== null) {
            return $refusal;
        }
        if ($action === 'install' && ($refusal = $this->installRefusal($id, $statuses)) !== null) {
            return $refusal;
        }
        if ($action !== 'install' && ! ($status['installed'] ?? false)) {
            return __(':name is not installed.', ['name' => $this->name($id)]);
        }
        if ($action === 'upgrade' && ($refusal = $this->upgradeRefusal($id, $status, $version)) !== null) {
            return $refusal;
        }
        if ($action === 'remove-old') {
            if (! isset($status['kept']['from'])) {
                return __('No old version is left from an upgrade.');
            }
            $version = (string) $status['kept']['from'];
        } elseif ($version !== null && ! in_array($action, ['install', 'upgrade'], true)) {
            return __('This version of :name is not offered.', ['name' => $this->name($id)]);
        } elseif ($version !== null && $action === 'install' && ! in_array($version, array_column($status['choices'] ?? [], 'major'), true)) {
            return __('This version of :name is not offered.', ['name' => $this->name($id)]);
        }

        $operation = ComponentOperation::create([
            'component' => $id,
            'action' => $action,
            'detail' => $version,
            'run' => 'c'.Str::lower(Str::random(23)),
            'user_id' => $user?->id,
        ]);
        RunComponentOperation::dispatch($operation);

        return $operation;
    }

    /**
     * 现在无法把数据库服务器升级到 $version 的原因，或 null。
     * 只接受 agent 提供的版本（下一个允许的主版本）；不得同时运行
     * 备份或还原。
     *
     * @param  array<string, mixed>  $status
     */
    public function upgradeRefusal(string $id, array $status, ?string $version): ?string
    {
        $offer = $status['upgrade'] ?? null;
        if (isset($status['kept']['from'])) {
            return __(':name is still kept from the last upgrade; remove it before upgrading again.', ['name' => self::releaseName($id, (string) $status['kept']['from'])]);
        }
        if (! isset($offer['to']) || $version !== (string) $offer['to']) {
            return __('An upgrade of :name to this version is not offered.', ['name' => $this->name($id)]);
        }
        if (! ($status['running'] ?? false)) {
            return __(':name is not running. Start it on the Services page first; only a running server is upgraded.', ['name' => $this->name($id)]);
        }
        if (app(Backups::class)->busy()) {
            return __('A backup or restore is running. Try again when it has finished.');
        }

        return null;
    }

    /**
     * 去掉 epoch 和构建后缀的软件包版本：
     * "8.4.13-1+ubuntu24.04.1+deb.sury.org+1" 即 "8.4.13-1"。
     */
    public static function shortVersion(?string $version): ?string
    {
        if ($version === null || $version === '') {
            return null;
        }

        return preg_replace(['/^\d+:/', '/\+.*$/', '/^v(?=\d)/'], '', $version);
    }

    /**
     * 组件安装的来源，供人查看：agent 以主机和路径的形式
     * 给出 apt 归档。Node.js、Composer 和
     * PostgreSQL 在 agent 查询之前就已知道。
     */
    public static function source(string $id, ?string $from): ?string
    {
        if ($from === null || $from === '') {
            return match (true) {
                str_starts_with($id, 'node') => 'nodejs.org',
                $id === 'composer' => 'getcomposer.org',
                $id === 'postgresql' => 'apt.postgresql.org',
                $id === 'mysql' => __('MySQL archive (repo.mysql.com)'),
                $id === 'mariadb' => __('MariaDB archive (dlm.mariadb.com)'),
                default => null,
            };
        }

        return match (true) {
            str_ends_with(Str::before($from, '/'), 'ubuntu.com') => __('Ubuntu archive'),
            str_contains($from, '/ondrej/php') || str_contains($from, 'sury.org') => 'packages.sury.org',
            str_starts_with($from, 'repo.mysql.com') => __('MySQL archive (repo.mysql.com)'),
            str_starts_with($from, 'dlm.mariadb.com') => __('MariaDB archive (dlm.mariadb.com)'),
            default => Str::before($from, '/'),
        };
    }

    /**
     * "MySQL 8.4 LTS"、"PostgreSQL 18"：数据库服务器的主版本。
     */
    public static function releaseName(string $id, string $major): string
    {
        return match ($id) {
            'mysql' => "MySQL {$major} LTS",
            'mariadb' => "MariaDB {$major} LTS",
            'postgresql' => "PostgreSQL {$major}",
            default => $major,
        };
    }

    /**
     * 数据库服务器可安装的主版本，按 agent 报告的形式（由 Cpx
     * 决定选哪个；默认的在前）。
     *
     * @param  list<array<string, mixed>>  $choices
     * @return list<array{major: string, name: string, version: ?string, source: ?string, default: bool}>
     */
    public static function choices(string $id, array $choices): array
    {
        return array_values(array_map(fn (array $c) => [
            'major' => (string) $c['major'],
            'name' => self::releaseName($id, (string) $c['major']),
            'version' => self::shortVersion($c['version'] ?? null),
            'source' => self::source($id, $c['from'] ?? null),
            'default' => (bool) ($c['default'] ?? false),
        ], array_filter($choices, fn ($c) => isset($c['major']))));
    }

    /**
     * 安装某组件将带来的版本和来源，用于确认提示；已安装或无法
     * 连接 agent 时为 null。在 agent 得知之前版本为 null（Node.js、
     * Composer 以及 apt 尚未列出的 PostgreSQL 归档会由 "Check for updates"
     * 和每晚的检查获取）。
     *
     * @return array{version: ?string, source: ?string, choices: list<array{major: string, name: string, version: ?string, source: ?string, default: bool}>}|null
     */
    public function candidate(string $id): ?array
    {
        $status = $this->statuses()[$id] ?? null;
        if ($status === null || ($status['installed'] ?? false)) {
            return null;
        }

        return [
            'version' => self::shortVersion($status['candidate'] ?? null),
            'source' => self::source($id, $status['candidate_from'] ?? null),
            'choices' => self::choices($id, $status['choices'] ?? []),
        ];
    }

    /**
     * 现在无法安装某组件的原因，或 null。
     *
     * @param  array<string, array<string, mixed>>  $statuses
     */
    public function installRefusal(string $id, array $statuses): ?string
    {
        $other = ['mysql' => 'mariadb', 'mariadb' => 'mysql'][$id] ?? null;
        if ($other !== null && ($statuses[$other]['installed'] ?? false)) {
            return __(':name is installed; :name2 cannot be installed at the same time.', ['name' => $this->name($other), 'name2' => $this->name($id)]);
        }

        return null;
    }

    /**
     * 当 Databases 正在安装数据库服务器时为 true，这样两个页面
     * 绝不会同时安装。
     */
    public function databaseSetupRunning(): bool
    {
        return ($this->databases->setup()['state'] ?? null) === 'installing';
    }

    /**
     * @param  array<string, mixed>|null  $status
     * @param  array<string, array<string, mixed>>  $statuses
     * @return array<string, mixed>
     */
    private function row(string $id, ?array $status, ?ComponentOperation $running, array $statuses): array
    {
        [$name, $description] = $this->meta($id);
        if ($id === 'roundcube' || $id === 'snappymail') {
            return $this->webmailRow($id, $name, $description);
        }
        $installed = (bool) ($status['installed'] ?? false);
        $busy = $running?->action ?? ($status['busy'] ?? null);
        if ($id === 'mysql' || $id === 'mariadb' || $id === 'postgresql') {
            $busy ??= $this->databaseSetupRunning() && in_array($id, $this->databases->setup()['products'] ?? [], true) ? 'install' : null;
        }
        $users = $installed ? $this->users($id) : [];

        return [
            'id' => $id,
            'name' => $name,
            'description' => $description,
            'known' => $status !== null,
            'installed' => $installed,
            'version' => self::shortVersion($status['version'] ?? null),
            'latest' => self::shortVersion($status['latest'] ?? null),
            'candidate' => $installed ? null : self::shortVersion($status['candidate'] ?? null),
            'source' => $installed ? null : self::source($id, $status['candidate_from'] ?? null),
            'choices' => $installed ? [] : self::choices($id, $status['choices'] ?? []),
            'upgrade' => $installed && isset($status['upgrade']['to']) ? ['from' => (string) $status['upgrade']['from'], 'to' => (string) $status['upgrade']['to'], 'name' => self::releaseName($id, (string) $status['upgrade']['to'])] : null,
            'kept' => $installed && isset($status['kept']['from']) ? ['from' => (string) $status['kept']['from'], 'name' => self::releaseName($id, (string) $status['kept']['from']), 'until' => $status['kept']['until'] ?? null] : null,
            'running' => (bool) ($status['running'] ?? false),
            'units' => $status['units'] ?? [],
            'busy' => $busy,
            'operation' => $running?->id,
            'default' => (bool) ($status['default'] ?? false),
            'settings' => $status['settings'] ?? null,
            'usage' => $installed ? $this->usage($id, $users, $status) : '—',
            'refusal' => $installed ? $this->removalRefusal($id, $status) : $this->installRefusal($id, $statuses),
        ];
    }

    /**
     * Usage 列所显示的内容。
     *
     * @param  list<string>  $users
     * @param  array<string, mixed>  $status
     */
    private function usage(string $id, array $users, array $status): string
    {
        $agent = $status['used_by'] ?? [];
        if ($id === 'nginx') {
            return __(':value site|:value sites', ['value' => Site::count()]);
        }
        if ($id === 'apache' || str_starts_with($id, 'php')) {
            $n = $id === 'apache' ? count($users) : Site::where('php_version', substr($id, 3))->count();
            $extra = array_values(array_filter($agent, fn ($u) => ! str_contains($u, '.') || str_contains($u, ' ')));

            return implode(' · ', array_filter([$n ? __(':n site|:n sites', ['n' => $n]) : null, ...$extra])) ?: __('Not used yet');
        }
        if (in_array($id, ['mysql', 'mariadb', 'postgresql'], true)) {
            $server = $id === 'postgresql' ? DatabaseServers::POSTGRESQL : DatabaseServers::MYSQL;
            $dbs = Database::where('server', $server)->count();
            $sites = Database::where('server', $server)->whereNotNull('site_id')->distinct()->count('site_id');

            return $dbs ? __(':dbs databases · :sites sites', ['dbs' => $dbs, 'sites' => $sites]) : __('No databases yet');
        }
        if (str_starts_with($id, 'node')) {
            return ($status['default'] ?? false) ? __('Used by builds') : __('Backup version');
        }

        return match ($id) {
            'redis' => $users ? __(':users Laravel application|:users Laravel applications', ['users' => count($users)]) : __('Not used yet'),
            'composer' => $users ? __(':users Laravel application|:users Laravel applications', ['users' => count($users)]) : __('On the command line'),
            'supervisor' => $agent ? trans_choice(':count program|:count programs', count($agent)) : __('Not used yet'),
            'fail2ban' => $this->mail->isSetUp() ? __('SSH and mail sign-ins') : __('SSH sign-ins'),
            'modsecurity' => ($status['settings']['mode'] ?? 'detect') === 'block' ? __('Blocking mode · level :level', ['level' => $status['settings']['paranoia'] ?? 1]) : __('Monitoring only · level :level', ['level' => $status['settings']['paranoia'] ?? 1]),
            'clamav' => __('Mail scanning (Rspamd)'),
            default => __('Installed'),
        };
    }

    /**
     * Roundcube 和 SnappyMail 是邮件服务器的 webmail：提供其中一个，
     * 在 Email settings 或此处选择。
     *
     * @return array<string, mixed>
     */
    private function webmailRow(string $id, string $name, string $description): array
    {
        $server = $this->mail->server();
        $served = $this->mail->servedWebmailApp();
        $installed = $this->mail->isSetUp() && $served === $id;
        $mailboxes = $installed ? Mailbox::count() : 0;
        $busy = null;
        if (($server['state'] ?? null) === 'installing') {
            $busy = match (true) {
                $this->mail->webmail() && $this->mail->webmailApp() === $id => $installed ? 'update' : 'install',
                $installed => 'remove',
                default => null,
            };
        }
        $snappy = $id === 'snappymail' && $installed;

        return [
            'id' => $id, 'name' => $name, 'description' => $description, 'known' => true,
            'version' => $snappy ? self::shortVersion($server['webmail_version'] ?? null) : null,
            'latest' => $snappy ? self::shortVersion($server['webmail_latest'] ?? null) : null,
            'candidate' => null, 'source' => null, 'choices' => [],
            'running' => true, 'units' => [], 'operation' => null, 'default' => false, 'settings' => null,
            'installed' => $installed,
            'busy' => $busy,
            'usage' => $installed ? ($mailboxes ? __(':mailboxes mailbox|:mailboxes mailboxes', ['mailboxes' => $mailboxes]) : __('No mailboxes yet')) : '—',
            'refusal' => $this->mail->isSetUp() ? null : __('Comes with the email server.'),
            'mail' => true,
        ];
    }

    /**
     * @return list<string>
     */
    private function databaseUsers(string $server, string $product): array
    {
        if (($this->databases->products()[$server] ?? null) !== $product) {
            return [];
        }
        $dbs = Database::where('server', $server)->orderBy('name')->pluck('name')->all();
        if ($dbs !== []) {
            return $dbs;
        }

        return DatabaseUser::where('server', $server)->orderBy('name')->pluck('name')->all();
    }

    /**
     * @param  Builder<LaravelApp>  $query
     * @return list<string>
     */
    private function laravelSites($query): array
    {
        return $query->with('site')->get()->map(fn (LaravelApp $a) => $a->site?->domain)->filter()->sort()->values()->all();
    }
}
