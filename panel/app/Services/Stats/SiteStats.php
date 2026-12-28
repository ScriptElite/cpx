<?php

namespace App\Services\Stats;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Locale;

/**
 * 读取一个站点（或多个站点）某个时间段的统计：总计、图表序列以及热门页面、
 * 来源、国家和机器人。
 *
 * 日期按面板时区计算。某时间段的访客数是每天去重访客之和，因此连续三天
 * 到访的人会计为三次，这与大多数托管统计的做法一致。
 */
class SiteStats
{
    public const KINDS = ['page', 'referrer', 'country', 'bot'];

    /** 时间段：key => 标签。 */
    public const PERIODS = [
        'today' => 'Today',
        '7d' => 'Last 7 days',
        '30d' => 'Last 30 days',
        'this-month' => 'This month',
        'last-month' => 'Last month',
        '12m' => 'Last 12 months',
    ];

    /** 明细表的标签页：kind => [标签, 列标题]。 */
    public const TABS = [
        'page' => ['Pages', 'Page'],
        'referrer' => ['Referrers', 'Site'],
        'country' => ['Countries', 'Country'],
        'bot' => ['Bots', 'Bot'],
    ];

    private const COUNTS = ['requests', 'bytes', 'visitors', 'pages', 'bot_requests', 'bot_bytes', 's2xx', 's3xx', 's4xx', 's5xx'];

    /**
     * 某个时间段覆盖的日期，以及其图表的分组方式（小时、天或月）。
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, step: string}
     */
    public static function range(string $period): array
    {
        $today = CarbonImmutable::now(config('cpx.timezone'))->startOfDay();

        return match ($period) {
            'today' => ['from' => $today, 'to' => $today, 'step' => 'hour'],
            '7d' => ['from' => $today->subDays(6), 'to' => $today, 'step' => 'day'],
            'this-month' => ['from' => $today->startOfMonth(), 'to' => $today, 'step' => 'day'],
            'last-month' => ['from' => $today->subMonthNoOverflow()->startOfMonth(), 'to' => $today->subMonthNoOverflow()->endOfMonth()->startOfDay(), 'step' => 'day'],
            '12m' => ['from' => $today->subMonthsNoOverflow(11)->startOfMonth(), 'to' => $today, 'step' => 'month'],
            default => ['from' => $today->subDays(29), 'to' => $today, 'step' => 'day'],
        };
    }

    /**
     * 各站点在该时间段内的总计。
     *
     * @param  list<int>  $sites
     * @return array<string, int>
     */
    public function totals(array $sites, string $period): array
    {
        ['from' => $from, 'to' => $to] = self::range($period);
        $row = (array) DB::table('site_stats_daily')->whereIn('site_id', $sites)
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->selectRaw(implode(', ', array_map(fn ($c) => "coalesce(sum({$c}), 0) as {$c}", self::COUNTS)))
            ->first();

        return array_map('intval', $row);
    }

    /**
     * 该时间段每小时、每天或每月一个数据点，没有空缺。
     *
     * @param  list<int>  $sites
     * @return list<array{at: CarbonImmutable, label: string, visitors: int, requests: int, bytes: int, pages: int, bot_requests: int}>
     */
    public function series(array $sites, string $period): array
    {
        ['from' => $from, 'to' => $to, 'step' => $step] = self::range($period);
        $tz = config('cpx.timezone');
        $cols = 'sum(visitors) as visitors, sum(requests) as requests, sum(bytes) as bytes, sum(pages) as pages, sum(bot_requests) as bot_requests';
        $points = [];
        if ($step === 'hour') {
            $rows = DB::table('site_stats_hourly')->whereIn('site_id', $sites)
                ->whereBetween('hour', [$from->utc()->toDateTimeString(), $from->addDay()->utc()->subSecond()->toDateTimeString()])
                ->groupBy('hour')->selectRaw("hour, {$cols}")->get()
                ->keyBy(fn ($r) => CarbonImmutable::parse($r->hour, 'UTC')->timezone($tz)->format('H'));
            for ($at = $from; $at->lt($from->addDay()); $at = $at->addHour()) {
                $points[] = self::point($at, $at->format('H:00'), $rows[$at->format('H')] ?? null);
            }

            return $points;
        }
        $query = DB::table('site_stats_daily')->whereIn('site_id', $sites)->whereBetween('day', [$from->toDateString(), $to->toDateString()]);
        if ($step === 'month') {
            $rows = $query->groupByRaw("to_char(day, 'YYYY-MM')")->selectRaw("to_char(day, 'YYYY-MM') as k, {$cols}")->get()->keyBy('k');
            for ($at = $from; $at->lte($to); $at = $at->addMonthNoOverflow()) {
                $points[] = self::point($at, self::monthName($at), $rows[$at->format('Y-m')] ?? null);
            }

            return $points;
        }
        $rows = $query->groupBy('day')->selectRaw("day::text as k, {$cols}")->get()->keyBy('k');
        for ($at = $from; $at->lte($to); $at = $at->addDay()) {
            $points[] = self::point($at, $at->format('d.m'), $rows[$at->toDateString()] ?? null);
        }

        return $points;
    }

    private static function point(CarbonImmutable $at, string $label, ?object $row): array
    {
        return [
            'at' => $at, 'label' => $label,
            'visitors' => (int) ($row->visitors ?? 0), 'requests' => (int) ($row->requests ?? 0),
            'bytes' => (int) ($row->bytes ?? 0), 'pages' => (int) ($row->pages ?? 0), 'bot_requests' => (int) ($row->bot_requests ?? 0),
        ];
    }

    /**
     * 该时间段内排名靠前的页面、来源、国家或机器人。占比基于该类别的
     * 总请求数（机器人则为字节数）。
     *
     * @param  list<int>  $sites
     * @return list<array{value: string, label: string, requests: int, bytes: int, visitors: int, share: float}>
     */
    public function items(array $sites, string $period, string $kind, int $limit = 50): array
    {
        ['from' => $from, 'to' => $to] = self::range($period);
        $base = DB::table('site_stats_items')->whereIn('site_id', $sites)->where('kind', $kind)
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()]);
        $total = (int) (clone $base)->sum($kind === 'bot' ? 'bytes' : 'requests');
        $rows = (clone $base)->where('value', '!=', '')->groupBy('value')
            ->selectRaw('value, sum(requests) as requests, sum(bytes) as bytes, sum(visitors) as visitors')
            ->orderByDesc($kind === 'country' ? 'visitors' : ($kind === 'bot' ? 'bytes' : 'requests'))->orderByDesc('requests')->orderBy('value')
            ->limit($limit)->get();

        return $rows->map(fn ($r) => [
            'value' => $r->value,
            'label' => self::label($kind, $r->value),
            'requests' => (int) $r->requests,
            'bytes' => (int) $r->bytes,
            'visitors' => (int) $r->visitors,
            'share' => $total > 0 ? ((int) ($kind === 'bot' ? $r->bytes : $r->requests)) / $total : 0.0,
        ])->all();
    }

    /**
     * 页面、来源、国家或机器人的显示方式。
     */
    public static function label(string $kind, string $value): string
    {
        return match ($kind) {
            'country' => self::country($value),
            'bot' => match ($value) {
                '-' => __('Without browser information'),
                'other-tool' => __('Other tools and libraries'),
                'other-bot' => __('Other bots'),
                default => $value,
            },
            default => $value,
        };
    }

    /**
     * TR 对应“Turkey”；未知国家代码返回“Unknown”。
     */
    public static function country(string $code): string
    {
        if ($code === '-' || strlen($code) !== 2) {
            return __('Unknown');
        }
        $name = class_exists(Locale::class) ? Locale::getDisplayRegion('-'.$code, app()->getLocale()) : '';

        return $name !== '' && $name !== $code ? $name : $code;
    }

    public static function monthName(CarbonImmutable $at): string
    {
        // “Eki 26” / “Oct 26”：Carbon 按读者语言显示月份简称。
        return $at->locale(app()->getLocale())->isoFormat('MMM').' '.$at->format('y');
    }

    /**
     * agent 是否已拥有其国家表。
     */
    public static function countriesReady(): bool
    {
        return (bool) Cache::get(StatsCollector::COUNTRIES_KEY, false);
    }

    /**
     * 各站点本月的流量和访客数，供站点列表和仪表盘使用：
     * site_id => [bytes, visitors]。
     *
     * @return array<int, array{bytes: int, visitors: int}>
     */
    public function thisMonth(): array
    {
        ['from' => $from, 'to' => $to] = self::range('this-month');

        return DB::table('site_stats_daily')->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->groupBy('site_id')->selectRaw('site_id, sum(bytes) as bytes, sum(visitors) as visitors')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->site_id => ['bytes' => (int) $r->bytes, 'visitors' => (int) $r->visitors]])->all();
    }
}
