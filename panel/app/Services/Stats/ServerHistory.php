<?php

namespace App\Services\Stats;

use App\Models\MonitorSample;
use App\Models\ServerStat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 服务器随时间变化的 CPU、内存、磁盘和网络：最近一天为实时监控的分钟级
 * 采样，最多 400 天为小时级行（由这些采样汇总而来）。
 */
class ServerHistory
{
    /** 系统标签页的时间范围：key => [标签, 分桶秒数]。 */
    public const RANGES = [
        '24h' => ['24 hours', 900],
        '7d' => ['7 days', 3600],
        '30d' => ['30 days', 4 * 3600],
        '12m' => ['12 months', 86400],
    ];

    /** 小时级行的保留时长。 */
    public const KEEP_DAYS = 400;

    /**
     * 服务器各文件系统已用和总的字节数（每个只统计一次），
     * 取自面板自身的视角。
     *
     * @return array{0: int, 1: int}|null
     */
    public static function disk(): ?array
    {
        $seen = [];
        $used = $total = 0;
        foreach ((array) config('cpx.disk_paths', ['/', '/home', '/var']) as $path) {
            $t = @disk_total_space($path);
            $f = @disk_free_space($path);
            if (! $t || $f === false || isset($seen[$t.':'.$f])) {
                continue;
            }
            $seen[$t.':'.$f] = true;
            $used += (int) ($t - $f);
            $total += (int) $t;
        }

        return $total > 0 ? [$used, $total] : null;
    }

    /**
     * 将每个已结束但尚未汇总的小时的分钟采样汇总为小时行，并删除早于
     * KEEP_DAYS 的行。返回新增的小时数。
     */
    public function rollup(): int
    {
        $last = ServerStat::max('hour');
        $since = $last ? CarbonImmutable::parse($last, 'UTC')->addHour() : CarbonImmutable::parse(MonitorSample::whereNull('site_id')->min('recorded_at') ?? now(), 'UTC')->startOfHour();
        $until = now()->utc()->startOfHour();
        $rows = DB::table('monitor_samples')->whereNull('site_id')
            ->where('recorded_at', '>=', $since->toDateTimeString())->where('recorded_at', '<', $until->toDateTimeString())
            ->groupByRaw("date_trunc('hour', recorded_at)")
            ->selectRaw("date_trunc('hour', recorded_at) as hour, avg(cpu) as cpu, max(cpu) as cpu_max, avg(memory) as memory, max(memory) as memory_max,
                max(memory_total) as memory_total, avg(disk_used) as disk_used, max(disk_total) as disk_total,
                coalesce(avg(net_rx), 0) * 3600 as net_rx, coalesce(avg(net_tx), 0) * 3600 as net_tx, coalesce(avg(load), 0) as load")
            ->get();
        foreach ($rows as $r) {
            ServerStat::updateOrCreate(['hour' => $r->hour], [
                'cpu' => round((float) $r->cpu, 2), 'cpu_max' => round((float) $r->cpu_max, 2),
                'memory' => (int) $r->memory, 'memory_max' => (int) $r->memory_max, 'memory_total' => (int) $r->memory_total,
                'disk_used' => $r->disk_used === null ? null : (int) $r->disk_used, 'disk_total' => $r->disk_total === null ? null : (int) $r->disk_total,
                'net_rx' => (int) $r->net_rx, 'net_tx' => (int) $r->net_tx, 'load' => round((float) $r->load, 2),
            ]);
        }
        ServerStat::where('hour', '<', now()->subDays(self::KEEP_DAYS))->delete();

        return $rows->count();
    }

    /**
     * 某个范围的数据点，最早的在前：CPU（平均值和峰值，占所有核心的百分比）、
     * 内存、磁盘（已用、总量）和网络（每个数据点内接收和发送的字节数）。
     *
     * @return list<array{at: CarbonImmutable, cpu: float, cpu_max: float, memory: int, memory_total: int, disk_used: ?int, disk_total: ?int, net_rx: int, net_tx: int}>
     */
    public function series(string $range): array
    {
        [, $bucket] = self::RANGES[$range] ?? self::RANGES['24h'];
        $tz = config('cpx.timezone');
        if ($range === '24h') {
            $since = now()->utc()->subDay();
            $rows = DB::table('monitor_samples')->whereNull('site_id')->where('recorded_at', '>=', $since)
                ->groupByRaw('b')
                ->selectRaw("floor(extract(epoch from recorded_at) / {$bucket}) as b, avg(cpu) as cpu, max(cpu) as cpu_max, avg(memory) as memory, max(memory_total) as memory_total,
                    avg(disk_used) as disk_used, max(disk_total) as disk_total, coalesce(avg(net_rx), 0) * {$bucket} as net_rx, coalesce(avg(net_tx), 0) * {$bucket} as net_tx")
                ->orderBy('b')->get();
        } elseif ($range === '12m') {
            // 面板时区的完整日期。
            $rows = DB::table('server_stats')->where('hour', '>=', now($tz)->subYear()->startOfDay()->utc())
                ->groupByRaw('b')
                ->selectRaw("to_char((hour at time zone 'UTC') at time zone ?, 'YYYY-MM-DD') as b, avg(cpu) as cpu, max(cpu_max) as cpu_max, avg(memory) as memory,
                    max(memory_total) as memory_total, avg(disk_used) as disk_used, max(disk_total) as disk_total, sum(net_rx) as net_rx, sum(net_tx) as net_tx", [$tz])
                ->orderBy('b')->get();
        } else {
            $days = $range === '7d' ? 7 : 30;
            $rows = DB::table('server_stats')->where('hour', '>=', now()->utc()->subDays($days))
                ->groupByRaw('b')
                ->selectRaw("floor(extract(epoch from hour) / {$bucket}) as b, avg(cpu) as cpu, max(cpu_max) as cpu_max, avg(memory) as memory, max(memory_total) as memory_total,
                    avg(disk_used) as disk_used, max(disk_total) as disk_total, sum(net_rx) as net_rx, sum(net_tx) as net_tx")
                ->orderBy('b')->get();
        }

        return $rows->map(fn ($r) => [
            'at' => $range === '12m' ? CarbonImmutable::parse($r->b, $tz) : CarbonImmutable::createFromTimestampUTC((int) $r->b * $bucket)->timezone($tz),
            'cpu' => round((float) $r->cpu, 1), 'cpu_max' => round((float) $r->cpu_max, 1),
            'memory' => (int) $r->memory, 'memory_total' => (int) $r->memory_total,
            'disk_used' => $r->disk_used === null ? null : (int) $r->disk_used, 'disk_total' => $r->disk_total === null ? null : (int) $r->disk_total,
            'net_rx' => (int) $r->net_rx, 'net_tx' => (int) $r->net_tx,
        ])->all();
    }

    /**
     * 某个范围的平均值和峰值，用于每张图表旁的文本。
     *
     * @param  list<array<string, mixed>>  $points
     * @return array{cpu: float, cpu_max: float, memory: int, memory_max: int, memory_total: int, disk_used: ?int, disk_total: ?int, net_rx: int, net_tx: int}
     */
    public static function summary(array $points): array
    {
        $n = max(count($points), 1);
        $last = $points === [] ? [] : end($points);
        $disk = array_values(array_filter(array_column($points, 'disk_used'), fn ($v) => $v !== null));

        return [
            'cpu' => round(array_sum(array_column($points, 'cpu')) / $n, 1),
            'cpu_max' => $points === [] ? 0.0 : max(array_column($points, 'cpu_max')),
            'memory' => (int) (array_sum(array_column($points, 'memory')) / $n),
            'memory_max' => $points === [] ? 0 : max(array_column($points, 'memory')),
            'memory_total' => (int) ($last['memory_total'] ?? 0),
            'disk_used' => $disk === [] ? null : (int) end($disk),
            'disk_total' => $last['disk_total'] ?? null,
            'net_rx' => array_sum(array_column($points, 'net_rx')),
            'net_tx' => array_sum(array_column($points, 'net_tx')),
        ];
    }
}
