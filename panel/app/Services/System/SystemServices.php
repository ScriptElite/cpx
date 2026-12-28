<?php

namespace App\Services\System;

use App\Models\Database;
use App\Models\DnsZone;
use App\Models\Mailbox;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Databases\DatabaseServers;
use App\Support\Badge;
use Illuminate\Support\Facades\Cache;

/**
 * 服务器的系统服务（服务页）：运行状态、启动时间及所用配置，通过 agent 执行
 * 启动、停止、重启和重载，以及最近的日志行和少数值得调整的设置。已停止或
 * 失败的服务会缓存起来供仪表盘和菜单使用，由 cpx:services-check 每分钟刷新，
 * 并在页面读取时刷新。
 */
class SystemServices
{
    public const PROBLEMS_KEY = 'services.problems';

    /** 分组及其在页面上的显示顺序。 */
    public const GROUPS = [
        'hosting' => 'Hosting services',
        'system' => 'System',
        'cpx' => 'Cpx\'s own services',
    ];

    /**
     * 页面提供的设置：section => [key => [标签, 单位, 最小值, 最大值,
     * 帮助, 类型]]。kind 省略时为 "number"，开/关为 "switch"，
     * 在此显示但在其他页面修改的值为 "link"。
     */
    public const SETTINGS = [
        'nginx' => [
            'worker_processes' => ['Worker processes', '', null, null, '"auto" gives one worker to each CPU core.'],
            'worker_connections' => ['Connections per worker', '', 128, 65535, 'Open connections at once = workers × this value.'],
            'client_max_body_mb' => ['Largest request body', 'MB', 1, 102400, 'The upload limit. Sites that keep PHP\'s post_max_size larger get their own limit.'],
            'keepalive_timeout' => ['Keep-alive time', 's', 0, 300, 'An idle browser connection is closed after this time.'],
        ],
        'database' => [
            'max_connections' => ['Most connections', '', 10, 10000, 'Total for all databases.'],
            'innodb_buffer_pool_mb' => ['InnoDB cache', 'MB', 32, 1048576, 'Frequently read data is kept in memory; at most half of the server\'s memory is recommended.'],
            'max_allowed_packet_mb' => ['Largest query packet', 'MB', 1, 1024, 'For large imports and BLOB fields.'],
        ],
        'postfix' => [
            'message_size_mb' => ['Largest message', 'MB', 1, 2048, 'Attachments included; base64 makes files about 35% larger.'],
        ],
        'apache' => [
            'max_request_workers' => ['Concurrent requests', '', 25, 2000, 'How many requests Apache serves at once; the rest wait in line. A total for every site that uses Apache.'],
            'timeout' => ['Request timeout', 's', 10, 300, 'A slow request is waited on this long at most. Nginx also waits for Apache 300 seconds at most.'],
        ],
        'postgresql' => [
            'shared_buffers_mb' => ['Cache (shared_buffers)', 'MB', 16, 1048576, 'Frequently read data is kept in memory; at most a quarter of the server\'s memory is recommended. Changing it restarts PostgreSQL.'],
            'effective_cache_size_mb' => ['Memory the planner assumes', 'MB', 64, 4194304, 'Allocates no memory; tells the query planner how large the file cache is. Half of the server\'s memory is recommended.'],
            'work_mem_mb' => ['Sort memory (work_mem)', 'MB', 1, 2048, 'Every sort and join may use this much memory; the rest is written to disk as temporary files.'],
            'maintenance_work_mem_mb' => ['Maintenance memory', 'MB', 16, 16384, 'For VACUUM and building indexes.'],
        ],
        'memcached' => [
            'memory_mb' => ['Memory', 'MB', 16, 65536, 'When full, the oldest entries are thrown out. Changing it restarts Memcached and empties the cache.'],
            'max_connections' => ['Most connections', '', 64, 65536, 'Connections open at the same time.'],
        ],
        'powerdns' => [
            'cache_ttl' => ['Answer cache', 's', 0, 86400, 'The answer to the same question is kept in memory this long; 0 turns the cache off. Record changes made in the panel clear the cache at once.'],
            'negquery_cache_ttl' => ['Negative answer cache', 's', 0, 86400, '"No such record" answers are kept in memory this long.'],
            'log_queries' => ['Query log', '', null, null, 'When on, every DNS query is written to this service\'s log. The log grows fast; turn it on while looking into a problem.', 'switch'],
            'axfr_allow' => ['Secondary name servers', '', null, null, 'Servers that copy and publish your zones. Changed on the Server DNS settings page, which also sets up the zones for them.', 'link'],
        ],
    ];

    /** @var list<array<string, mixed>>|null */
    private ?array $list = null;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly DatabaseServers $databases,
    ) {}

    /**
     * agent 已知的所有已安装服务；无法连接 agent 时返回 null
     * （若 agent 返回错误，则会设置 $error）。
     *
     * @return list<array<string, mixed>>|null
     */
    public function list(?string &$error = null): ?array
    {
        if ($this->list !== null) {
            return $this->list;
        }
        try {
            $list = (array) ($this->agent->call('service.list', [], 30)['services'] ?? []);
        } catch (AgentException $e) {
            $error = $e instanceof AgentUnavailableException ? null : $e->reason;

            return null;
        }
        $this->list = array_values(array_map(fn ($s) => ($s['protected'] ?? '') === '' ? $s : ['protected' => self::protectedReason($s['unit'])] + $s, $list));
        $this->remember($this->list);

        return $this->list;
    }

    /**
     * 服务不能被停止的原因，以页面上的措辞表述。
     */
    public static function protectedReason(string $unit): string
    {
        return match ($unit) {
            'ssh' => __('The way into the server; if it is stopped you cannot get into the server over SSH.'),
            'cpx-agent' => __('The panel manages the server with it; it cannot be stopped.'),
            default => __('The panel does not work without it; it cannot be stopped.'),
        };
    }

    /**
     * 按 unit 查找某个服务，或 null。
     *
     * @return array<string, mixed>|null
     */
    public function find(string $unit, ?string &$error = null): ?array
    {
        foreach ($this->list($error) ?? [] as $s) {
            if ($s['unit'] === $unit) {
                return $s;
            }
        }

        return null;
    }

    /**
     * 按页面显示方式分组的服务。
     *
     * @param  list<array<string, mixed>>  $list
     * @return array<string, list<array<string, mixed>>>
     */
    public function grouped(array $list): array
    {
        $out = [];
        foreach (array_keys(self::GROUPS) as $group) {
            $rows = array_values(array_filter($list, fn ($s) => ($s['group'] ?? 'system') === $group));
            if ($rows !== []) {
                $out[$group] = $rows;
            }
        }

        return $out;
    }

    /**
     * 已停止或失败的服务，按上次看到的状态。
     *
     * @return list<array{unit: string, name: string, state: string}>
     */
    public static function problems(): array
    {
        return Cache::get(self::PROBLEMS_KEY, []);
    }

    /**
     * 自缓存被清空以来是否已读取过服务状态。
     */
    public static function checked(): bool
    {
        return Cache::has(self::PROBLEMS_KEY);
    }

    /**
     * 从 agent 刷新问题列表。
     */
    public function refresh(): void
    {
        $this->list = null;
        $this->list();
    }

    /**
     * 服务需要关注时为 true：已失败，或设为开机启动但当前未运行。
     *
     * @param  array<string, mixed>  $s
     */
    public static function isProblem(array $s): bool
    {
        return ($s['state'] ?? '') === 'failed'
            || (($s['state'] ?? '') === 'inactive' && ($s['enabled'] ?? '') === 'enabled');
    }

    /**
     * 按页面显示方式表示的状态。
     *
     * @param  array<string, mixed>  $s
     */
    public static function badge(array $s): Badge
    {
        return match ($s['state'] ?? '') {
            'active', 'reloading' => new Badge(__('Running'), 'ok'),
            'activating' => new Badge(__('Starting'), 'info', true),
            'deactivating' => new Badge(__('Stopping'), 'info', true),
            'failed' => new Badge(__('Failed'), 'crit'),
            default => self::isProblem($s) ? new Badge(__('Stopped'), 'crit') : new Badge(__('Off'), 'muted'),
        };
    }

    /**
     * @param  array<string, mixed>  $s
     */
    public static function running(array $s): bool
    {
        return in_array($s['state'] ?? '', ['active', 'reloading', 'activating'], true);
    }

    /**
     * @param  list<array<string, mixed>>  $list
     */
    private function remember(array $list): void
    {
        $problems = array_values(array_map(
            fn ($s) => ['unit' => $s['unit'], 'name' => $s['name'], 'state' => $s['state']],
            array_filter($list, fn ($s) => self::isProblem($s)),
        ));
        Cache::forever(self::PROBLEMS_KEY, $problems);
    }

    /**
     * 停止或重启该服务会中断什么，用一句话说明；客户无感知时返回 null。
     */
    public function affects(string $unit): ?string
    {
        $sites = fn (int $n) => $n === 1 ? __('1 site') : __(':n site|:n sites', ['n' => $n]);
        $text = match (true) {
            $unit === 'nginx' => ($n = Site::count()) ? __('All sites (:n) stop answering.', ['n' => $sites($n)]) : null,
            $unit === 'apache2' => ($n = Site::where('web_server', Site::APACHE)->count()) ? __('The :n behind Apache stop answering.', ['n' => $sites($n)]) : null,
            (bool) preg_match('/^php(\d\.\d)-fpm$/', $unit, $m) => ($n = Site::where('php_version', $m[1])->count()) ? __(':n using PHP :m cannot open PHP pages.', ['m' => $m[1], 'n' => $sites($n)]) : null,
            in_array($unit, ['mysql', 'mariadb'], true) => ($n = Database::where('server', DatabaseServers::MYSQL)->count()) ? __(':n database cannot be connected to.|:n databases cannot be connected to.', ['n' => $n]) : null,
            str_starts_with($unit, 'postgresql@') && str_ends_with($unit, '-main') => ($n = Database::where('server', DatabaseServers::POSTGRESQL)->count()) ? __(':n PostgreSQL database cannot be connected to.|:n PostgreSQL databases cannot be connected to.', ['n' => $n]) : null,
            $unit === 'pdns@cpx' => ($n = DnsZone::count()) ? __('The DNS records of :n domain go unanswered.|The DNS records of :n domains go unanswered.', ['n' => $n]) : null,
            in_array($unit, ['postfix', 'dovecot'], true) => ($n = Mailbox::count()) ? ($unit === 'postfix' ? __(':n mailbox cannot send or receive mail.|:n mailboxes cannot send or receive mail.', ['n' => $n]) : __(':n mailbox cannot reach its mail.|:n mailboxes cannot reach their mail.', ['n' => $n])) : null,
            $unit === 'rspamd', $unit === 'redis-server@cpx-mail' => Mailbox::count() ? __('Incoming mail cannot pass the spam check and waits.') : null,
            $unit === 'clamav-daemon' => Mailbox::count() ? __('Mail cannot pass the virus scan.') : null,
            $unit === 'memcached' => __('Applications that use Memcached cannot reach the cache.'),
            $unit === 'supervisor' => __('The programs in Supervisor stop.'),
            $unit === 'cron' => __('Scheduled tasks do not run.'),
            default => null,
        };

        return $text;
    }

    /**
     * 停止或重启操作的确认信息。
     *
     * @param  array<string, mixed>  $service
     * @return array{title: string, text: string, button: string, danger: bool}
     */
    public function confirmation(array $service, string $action): array
    {
        $name = $service['name'] ?? $service['unit'];
        $affects = $this->affects($service['unit']);
        if ($action === 'stop') {
            $boot = ($service['enabled'] ?? '') === 'enabled' ? __(' It starts by itself when the server boots.') : '';

            return ['title' => __('Stop :name?', ['name' => $name]), 'text' => ($affects ?? __('Everything that uses this service stops.')).' '.__('It does not run until you start it.').$boot, 'button' => __('Stop'), 'danger' => true];
        }

        return ['title' => __('Restart :name?', ['name' => $name]), 'text' => trim(__('There will be a few seconds of downtime. :affects The configuration file is checked first; if it has errors, the service is not touched.', ['affects' => $affects])), 'button' => __('Restart'), 'danger' => false];
    }

    /**
     * 执行一个操作。返回服务的最新状态，或失败原因。
     *
     * @return array<string, mixed>|string
     */
    public function act(string $unit, string $action): array|string
    {
        try {
            $status = (array) $this->agent->call('service.action', ['unit' => $unit, 'action' => $action], 120);
        } catch (AgentException $e) {
            return self::message($e);
        }
        $this->refresh();

        return $status;
    }

    /**
     * 服务最新的 journal 日志行。
     *
     * @return list<string>|string
     */
    public function logs(string $unit, int $lines = 50): array|string
    {
        try {
            return array_values((array) ($this->agent->call('service.logs', ['unit' => $unit, 'lines' => $lines], 30)['lines'] ?? []));
        } catch (AgentException $e) {
            return self::message($e);
        }
    }

    /**
     * 服务的某个设置分区，按页面编辑的形式返回。
     *
     * @return array<string, mixed>|string
     */
    public function settings(string $unit, string $section): array|string
    {
        try {
            return (array) ($this->agent->call('service.settings', ['unit' => $unit], 30)[$section] ?? []);
        } catch (AgentException $e) {
            return self::message($e);
        }
    }

    /**
     * 应用某个设置分区。返回新的取值，或无法应用的原因。
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|string
     */
    public function applySettings(string $unit, string $section, array $values): array|string
    {
        // 页面只编辑其中部分设置；仅由优化建议设置的项目保持原值。
        $current = $this->settings($unit, $section);
        if (is_string($current)) {
            return $current;
        }
        $values = array_merge($current, $values);
        try {
            $res = (array) $this->agent->call('service.settings.apply', ['unit' => $unit, $section => $values], 300);
        } catch (AgentException $e) {
            return self::message($e);
        }

        return (array) ($res[$section] ?? []);
    }

    public static function message(AgentException $e): string
    {
        if ($e instanceof AgentUnavailableException) {
            return __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".');
        }
        // agent 常见的拒绝信息，改用面板的措辞。
        $patterns = [
            '/^configuration test failed, .+? was left as it is: (.*)$/s' => __('The configuration file failed the check; the service was not touched. Error: $1'),
            '/^the service refused the settings, nothing was changed: (.*)$/s' => __('The service did not accept the new settings; nothing changed. Error: $1'),
            '/^(.+) is not running; start it first$/' => __('$1 is not running; start it first.'),
            '/^(.+) cannot be stopped: .*$/s' => __('$1 can\'t be stopped.'),
            '/^.+ is not a service Cpx manages.*$/s' => __('This service is not on the server.'),
        ];
        foreach ($patterns as $pattern => $text) {
            if (preg_match($pattern, $e->reason)) {
                return preg_replace($pattern, $text, $e->reason);
            }
        }

        return $e->reason;
    }
}
