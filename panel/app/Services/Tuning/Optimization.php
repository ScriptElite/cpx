<?php

namespace App\Services\Tuning;

use App\Models\LaravelApp;
use App\Models\Site;
use App\Models\TuningChange;
use App\Models\TuningSample;
use App\Services\Agent\AgentException;
use App\Services\System\SystemServices;
use App\Support\When;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * 优化页面针对某个服务展示的全部内容（数据库服务器、PHP-FPM 版本、Nginx、
 * 客户 PostgreSQL、Memcached，或各站点的 Redis 实例整体）：测量摘要、
 * 带状态的建议（新建、已计划、观察中、已回滚）、保持原样且说明原因的设置、
 * 内存预算、上周的变更，以及数据库服务器的慢语句，并附上 Cpx AI 撰写的说明。
 * 在自动级别下，它还会自行应用小幅变更。
 */
class Optimization
{
    /** 优化关注的数据库服务器。 */
    public const UNITS = ['mysql', 'mariadb'];

    /** 各站点 PHP-FPM 进程池的加锁“单元”，无论其运行哪个版本。 */
    public const SITE_LOCKS = 'php-sites';

    /** 各站点自有 Redis 实例的“单元”，一起测量。 */
    public const REDIS = 'redis-sites';

    /** 概览页中各类别的排列顺序。 */
    public const ORDER = ['database', 'php', 'postgresql', 'nginx', 'memcached', 'redis'];

    public function __construct(
        private readonly Samples $samples,
        private readonly MysqlAdvisor $advisor,
        private readonly PhpAdvisor $php,
        private readonly SlowQueries $slow,
        private readonly TuningSettings $settings,
        private readonly AiNotes $ai,
        private readonly SystemServices $services,
        private readonly Tuner $tuner,
        private readonly NginxAdvisor $nginx,
        private readonly PostgresAdvisor $postgres,
        private readonly MemcachedAdvisor $memcached,
        private readonly RedisAdvisor $redis,
    ) {}

    /**
     * 某个单元在优化中属于哪类服务：database、php、
     * nginx、postgresql、memcached、redis，优化不关注的则为 null。
     */
    public static function kind(string $unit): ?string
    {
        return match (true) {
            in_array($unit, self::UNITS, true) => 'database',
            (bool) preg_match('/^php\d\.\d-fpm$/', $unit) => 'php',
            $unit === 'nginx' => 'nginx',
            (bool) preg_match('/^postgresql@\d+-main$/', $unit) => 'postgresql',
            $unit === 'memcached' => 'memcached',
            $unit === self::REDIS => 'redis',
            default => null,
        };
    }

    /**
     * 某个单元的每条建议会修改哪些设置（服务的 → 设置），用于加锁：
     * 建议键 => 设置。
     *
     * @return array<string, string>
     */
    public static function fields(string $unit): array
    {
        return match (self::kind($unit)) {
            'database' => MysqlAdvisor::FIELDS,
            'nginx' => NginxAdvisor::FIELDS,
            'postgresql' => PostgresAdvisor::FIELDS,
            'memcached' => MemcachedAdvisor::FIELDS,
            default => [],
        };
    }

    /**
     * 应用建议对服务的影响：无、重载（进行中的请求会结束）或重启
     * （有几秒钟不可用）。
     */
    public static function disruption(string $unit, string $key): string
    {
        return match (self::kind($unit)) {
            'php', 'nginx' => 'reload',
            'postgresql' => $key === 'pg_shared_buffers' ? 'restart' : 'reload',
            'memcached' => 'restart',
            default => 'none',
        };
    }

    /**
     * 用文字描述影响：短版本（卡片上）或长版本（应用对话框中）。
     */
    public static function disruptionText(string $unit, string $disruption, bool $long = false): string
    {
        $kind = self::kind($unit);

        return match (true) {
            $disruption === 'reload' && $kind === 'php' => $long ? __('None. PHP-FPM reloads: running requests finish, OPcache fills up again.') : __('PHP-FPM reloads, requests are not cut off'),
            $disruption === 'reload' && $kind === 'nginx' => $long ? __('None. Nginx reloads: open connections finish.') : __('Nginx reloads, connections are not cut'),
            $disruption === 'reload' => $long ? __('None. PostgreSQL rereads its settings; open connections go on.') : __('PostgreSQL rereads its settings, connections are not cut'),
            $disruption === 'restart' && $kind === 'memcached' => $long ? __('A few seconds. Memcached restarts with an empty cache; sites compute their data again. The maintenance window is recommended.') : __('Memcached restarts, the cache empties'),
            $disruption === 'restart' => $long ? __('A few seconds. PostgreSQL restarts; open connections drop and applications reconnect. The maintenance window is recommended.') : __('PostgreSQL restarts, connections drop for a few seconds'),
            default => $long ? __('None. Applied to the running server without a restart.') : __('Applied without downtime'),
        };
    }

    /** 建议下方的说明：变更写入何处、如何观察。 */
    public static function footer(string $unit): string
    {
        $watch = ['minutes' => Tuner::WATCH_MINUTES, 'days' => Tuner::UNDO_DAYS];

        return match (self::kind($unit)) {
            'php' => __('OPcache settings go into this PHP version\'s php.ini defaults, worker settings into the site\'s PHP settings; PHP-FPM reloads and running requests finish. The next :minutes minutes are watched; if the service stops or the server starts swapping, the old value comes back by itself. Applied changes can be undone for :days days.', $watch),
            'nginx' => __('Changes are written to Nginx\'s settings, the configuration is tested and Nginx reloads. The next :minutes minutes are watched; if the service stops, the old value comes back by itself. Applied changes can be undone for :days days.', $watch),
            'postgresql' => __('Changes are written to PostgreSQL\'s Cpx settings file (conf.d/zz-cpx-tuning.conf) and checked by PostgreSQL; a cache change needs a restart. The next :minutes minutes are watched; if the service stops or the server starts swapping, the old value comes back by itself. Applied changes can be undone for :days days.', $watch),
            'memcached' => __('Changes are written to /etc/memcached.conf; Memcached restarts with an empty cache. The next :minutes minutes are watched; if the service stops or the server starts swapping, the old value comes back by itself. Applied changes can be undone for :days days.', $watch),
            'redis' => __('Every Laravel application has its own Redis. The new memory limit is given to the running Redis without a restart and written to its settings file. The next :minutes minutes are watched; if the server starts swapping, the old value comes back by itself. Applied changes can be undone for :days days.', $watch),
            default => __('Every change is written to the configuration file and applied to the running server without a restart. It is watched for the next :minutes minutes; if the service stops or the server starts swapping, the old value comes back by itself. Applied changes can be undone for :days days.', $watch),
        };
    }

    /** 某个单元的建议展示在哪个页面。 */
    public static function url(string $unit): string
    {
        return $unit === self::REDIS ? route('services.redis') : route('services.show', ['unit' => $unit, 'tab' => 'recs']);
    }

    public static function supports(string $unit): bool
    {
        return self::kind($unit) !== null;
    }

    /**
     * 优化关注的运行中服务，按 ORDER 排列：数据库服务器、PHP-FPM 版本、
     * PostgreSQL、Nginx、Memcached，以及站点的 Redis 实例
     * （当有 Laravel 应用使用时）。
     *
     * @return list<array<string, mixed>>
     */
    public function servers(): array
    {
        $list = array_values(array_filter($this->services->list() ?? [], fn ($s) => self::supports($s['unit'])
            && in_array($s['state'] ?? '', ['active', 'reloading'], true)));
        if (LaravelApp::whereNotNull('redis_port')->exists()) {
            $list[] = ['unit' => self::REDIS, 'name' => __('Redis (site caches)'), 'state' => 'active'];
        }
        $rank = fn ($s) => [array_search(self::kind($s['unit']), self::ORDER, true), $s['unit']];
        usort($list, fn ($a, $b) => $rank($a) <=> $rank($b));

        return $list;
    }

    /**
     * 测量每个运行中的服务（每小时一次），按需更新 AI 说明，
     * 在自动级别下应用小幅变更，并清理旧的测量数据。
     *
     * @return array<string, string> 单元 => 结果
     */
    public function measureAll(): array
    {
        $out = [];
        if ($this->settings->enabled()) {
            foreach ($this->servers() as $s) {
                try {
                    $this->samples->record($s['unit']);
                    $out[$s['unit']] = 'measured';
                } catch (AgentException $e) {
                    $out[$s['unit']] = $e->reason;

                    continue;
                }
                $this->refreshAi($s['unit']);
                if ($change = $this->autoApply($s['unit'])) {
                    $out[$s['unit']] .= ', '.$change->key.' '.$change->status;
                }
            }
        }
        $this->samples->prune();

        return $out;
    }

    /**
     * 在自动级别下：应用一条仍处于窄幅区间内的建议（数值的任一方向变化不超过
     * AUTO_BAND，且在内存预算内），每个服务每天至多一条。无需重载的变更立即执行，
     * 重载留到维护窗口；会重启服务的变更留给人处理。上周被人撤销、
     * 或被服务器回滚的建议也留给人处理。
     */
    public function autoApply(string $unit): ?TuningChange
    {
        if ($this->settings->level() !== TuningSettings::AUTO) {
            return null;
        }
        if (TuningChange::where('unit', $unit)->whereNull('user_id')->where('status', '!=', 'dismissed')->where('created_at', '>=', now()->subDay())->exists()) {
            return null;
        }
        foreach ($this->report($unit)['cards'] as $card) {
            // 重启绝不会自动执行。
            if ($card['state'] !== 'new' || $card['blocked'] !== null || ! self::inBand($card) || ($card['disruption'] ?? 'none') === 'restart') {
                continue;
            }
            if (TuningChange::where('unit', $unit)->where('key', $card['key'])->whereIn('status', ['undone', 'rolled_back'])
                ->where('updated_at', '>=', now()->subDays(Tuner::UNDO_DAYS))->exists()) {
                continue;
            }
            $result = $this->tuner->apply($unit, $card, ($card['disruption'] ?? 'none') === 'none', null);
            self::forgetCount($unit);

            return is_string($result) ? null : $result;
        }

        return null;
    }

    /**
     * 建议是否处于自动级别的区间内：数值相对自身的变化不超过
     * TuningSettings::AUTO_BAND。
     *
     * @param  array<string, mixed>  $s
     */
    public static function inBand(array $s): bool
    {
        if (! preg_match('/^(mb|num):(\d+)$/', (string) ($s['from_raw'] ?? ''), $from) || ! preg_match('/^(mb|num):(\d+)$/', (string) ($s['to_raw'] ?? ''), $to)) {
            return false;
        }
        $a = (int) $from[2];
        $b = (int) $to[2];

        return $a > 0 && abs($b - $a) <= TuningSettings::AUTO_BAND * $a;
    }

    public function refreshAi(string $unit, bool $force = false): bool
    {
        $report = $this->analyze($unit, false);
        if ($report === null) {
            return false;
        }

        return $this->ai->refresh($unit, $report, $this->slow->list($unit)['rows'], $force);
    }

    /**
     * 规则为服务器给出的建议，基于其最新测量。
     *
     * @return array<string, mixed>|null 首次测量之前为 null
     */
    public function analyze(string $unit, bool $withAi = true): ?array
    {
        $latest = $this->samples->latest($unit);
        if ($latest === null) {
            return null;
        }
        $budget = MemoryBudget::from($latest->data, $this->settings->memoryPercent(), $this->samples->peak($unit, 'php-fpm'));
        $ai = $withAi && $this->ai->available() ? $this->ai->for($unit)['suggestions'] : [];
        $advisor = match (self::kind($unit)) {
            'php' => $this->php,
            'nginx' => $this->nginx,
            'postgresql' => $this->postgres,
            'memcached' => $this->memcached,
            'redis' => $this->redis,
            default => $this->advisor,
        };
        $report = $advisor->analyze($latest, $this->samples->since($latest), $budget, $ai);
        $report['sample'] = $latest;
        $report['service'] = $unit;

        return $report;
    }

    /**
     * “建议”标签页。
     *
     * @return array<string, mixed>
     */
    public function report(string $unit): array
    {
        $report = $this->analyze($unit);
        if ($report === null) {
            return ['measured' => false, 'cards' => [], 'recent' => $this->recent($unit), 'slow' => $this->slowRows($unit), 'count' => 0, 'kind' => self::kind($unit), 'footer' => self::footer($unit)];
        }
        /** @var TuningSample $sample */
        $sample = $report['sample'];
        $changes = TuningChange::where('unit', $unit)->where('updated_at', '>=', now()->subDays(Tuner::UNDO_DAYS))->latest('id')->get();
        $locked = $this->settings->locked($unit) + $this->settings->locked(self::SITE_LOCKS);
        $cards = [];
        foreach ($report['suggestions'] as $s) {
            $key = $s['key'];
            if (isset($locked[$key])) {
                $report['fine'][] = [$s['title'], $s['setting'], $s['from_label'], __('Locked (:date, :name): optimization makes no suggestions for this setting.', [
                    'date' => When::date(Carbon::parse($locked[$key][1])), 'name' => $locked[$key][0]])];

                continue;
            }
            $mine = $changes->where('key', $key);
            $pending = $mine->firstWhere('status', 'scheduled');
            if ($pending === null && $mine->contains(fn ($c) => $c->status === 'watching'
                || ($c->status === 'dismissed' || $c->status === 'rolled_back') && $c->updated_at->gt(now()->subDays(Tuner::UNDO_DAYS)))) {
                continue;
            }
            $cards[] = ['state' => $pending ? 'scheduled' : 'new', 'change' => $pending, ...$s];
        }
        // 正在观察中的变更，以及今天被回滚的变更，继续显示。
        foreach ($changes as $c) {
            if ($c->status === 'watching' || ($c->status === 'rolled_back' && $c->finished_at?->gt(now()->subDay()))) {
                array_unshift($cards, ['state' => $c->status === 'watching' ? 'watching' : 'rolled', 'change' => $c, 'key' => $c->key,
                    'title' => $c->title, 'from_label' => $c->from_label, 'to_label' => $c->to_label, 'setting' => self::setting($c->key),
                    'disruption' => self::disruption($unit, $c->key)]);
            }
        }

        return [
            ...$report,
            'cards' => $cards,
            'count' => count(array_filter($cards, fn ($c) => $c['state'] === 'new')),
            'recent' => $this->recent($unit),
            'slow' => $this->slowRows($unit),
            'measured_at' => $sample->created_at,
            'machine' => $sample->data,
            'kind' => self::kind($unit),
            'footer' => self::footer($unit),
        ];
    }

    /**
     * 上周内仍然生效的变更，最新的在前。
     *
     * @return Collection<int, TuningChange>
     */
    public function recent(string $unit): Collection
    {
        return TuningChange::where('unit', $unit)->whereIn('status', TuningChange::IN_FORCE)
            ->where('applied_at', '>=', now()->subDays(Tuner::UNDO_DAYS))->with('user')->latest('applied_at')->get();
    }

    /**
     * 带有 AI 说明的慢语句。
     *
     * @param  list<int>|null  $siteIds
     * @return array{rows: list<array<string, mixed>>, hours: float, available: bool}
     */
    public function slowRows(string $unit, ?array $siteIds = null): array
    {
        if (self::kind($unit) !== 'database') {
            return ['rows' => [], 'hours' => 0, 'available' => false];
        }
        $list = $this->slow->list($unit, $siteIds);
        $notes = $this->ai->available() ? $this->ai->for($unit)['queries'] : [];
        foreach ($list['rows'] as &$row) {
            $row['ai'] = $notes[$row['digest']] ?? null;
        }

        return $list;
    }

    /**
     * 新建议的数量，用于标签页徽标。
     */
    public function count(string $unit): int
    {
        if (! $this->settings->enabled()) {
            return 0;
        }

        return (int) Cache::remember('tuning.count.'.$unit, 60, fn () => (int) ($this->report($unit)['count'] ?? 0));
    }

    public static function forgetCount(string $unit): void
    {
        Cache::forget('tuning.count.'.$unit);
    }

    public static function setting(string $key): string
    {
        if (preg_match('/^fpm_(children|pm):(\d+)$/', $key, $m)) {
            return ($m[1] === 'children' ? 'pm.max_children' : 'pm').' · '.(Site::whereKey((int) $m[2])->value('domain') ?? '—');
        }
        if (preg_match('/^redis_memory:(\d+)$/', $key, $m)) {
            return 'maxmemory · '.(LaravelApp::with('site')->find((int) $m[1])?->site?->domain ?? '—');
        }

        return [
            'buffer_pool' => 'innodb_buffer_pool_size', 'tmp_table' => 'tmp_table_size, max_heap_table_size', 'max_connections' => 'max_connections',
            'table_open_cache' => 'table_open_cache', 'io_capacity' => 'innodb_io_capacity', 'slow_log' => 'slow_query_log, long_query_time',
            'opcache_enable' => 'opcache.enable', 'opcache_memory' => 'opcache.memory_consumption', 'opcache_strings' => 'opcache.interned_strings_buffer',
            'opcache_files' => 'opcache.max_accelerated_files',
            'nginx_connections' => 'worker_connections', 'nginx_nofile' => 'worker_rlimit_nofile', 'nginx_workers' => 'worker_processes',
            'pg_shared_buffers' => 'shared_buffers', 'pg_work_mem' => 'work_mem', 'pg_effective_cache' => 'effective_cache_size',
            'pg_io' => 'random_page_cost, effective_io_concurrency', 'memcached_memory' => '-m', 'memcached_connections' => '-c',
        ][$key] ?? $key;
    }

    /**
     * 当前规则生成的、键为 $key 的建议（用于应用）。
     *
     * @return array<string, mixed>|null
     */
    public function suggestion(string $unit, string $key): ?array
    {
        foreach ($this->analyze($unit)['suggestions'] ?? [] as $s) {
            if ($s['key'] === $key) {
                return $s;
            }
        }

        return null;
    }
}
