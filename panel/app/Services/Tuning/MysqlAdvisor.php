<?php

namespace App\Services\Tuning;

use App\Models\TuningSample;
use App\Support\Bytes;
use App\Support\Num;

/**
 * 根据某个 MySQL 或 MariaDB 服务器的两次测量为其计算建议：使用成熟的规则，
 * 每次结果一致，每条都附带仍然安全的取值区间。AI 只能在该区间内选取一个值
 * 并给出解释；它绝不自行写入设置。
 *
 * 每条建议都包含对 agent 数据库设置的更改（values）、占用的内存（memory_mb）
 * 以及原因。无法放入内存预算的建议会被保留，并标记为受阻，同时说明所需内存。
 */
class MysqlAdvisor
{
    /** 建议按照此顺序提供。 */
    public const KEYS = ['buffer_pool', 'tmp_table', 'max_connections', 'table_open_cache', 'io_capacity', 'slow_log'];

    /** 每条建议所修改的设置字段（设置）。 */
    public const FIELDS = [
        'buffer_pool' => 'innodb_buffer_pool_mb',
        'max_connections' => 'max_connections',
    ];

    /** 从内存提供的读取占比低于此值时，说明缓冲池太小。 */
    public const HIT_TARGET = 99.0;

    /** 写入磁盘的临时表占比达到此值就值得处理。 */
    public const TMP_DISK_LIMIT = 25.0;

    /**
     * @param  array<string, array{text?: string, value?: int}>  $ai  按建议键索引的 AI 说明
     * @return array{measured: bool, hours: float, cells: list<array{0: string, 1: string, 2: string, 3: string}>,
     *     suggestions: list<array<string, mixed>>, fine: list<array{0: string, 1: string, 2: string, 3: string}>, budget: array<string, mixed>}
     */
    public function analyze(TuningSample $latest, ?TuningSample $since, MemoryBudget $budget, array $ai = []): array
    {
        $m = new Measured($latest, $since);
        $out = ['measured' => true, 'hours' => $m->hours, 'cells' => $this->cells($m), 'suggestions' => [], 'fine' => []];
        foreach (self::KEYS as $key) {
            $s = $this->{'suggest'.str_replace('_', '', ucwords($key, '_'))}($m, $out['fine']);
            if ($s === null) {
                continue;
            }
            $s['key'] = $key;
            // AI 可以在安全区间内调整该值。
            $value = $ai[$key]['value'] ?? null;
            if (is_int($value) && isset($s['range']) && $value >= $s['range'][0] && $value <= $s['range'][1] && $value !== $s['target']) {
                $s = $this->retarget($m, $s, $value);
            }
            $s['why_ai'] = isset($ai[$key]['text']) ? (string) $ai[$key]['text'] : null;
            $s['blocked'] = $budget->reserve($s['memory_mb']);
            $out['suggestions'][] = $s;
        }
        $out['fine'][] = [__('Data safety'), 'innodb_flush_log_at_trx_commit', $m->var('innodb_flush_log_at_trx_commit', '1'),
            __('Cpx does not change this: data safety is not traded for speed.')];
        $out['budget'] = $budget->summary();

        return $out;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string}> 标签、值、备注、语气
     */
    private function cells(Measured $m): array
    {
        $hit = $m->hitRatio();
        $tmp = $m->tmpDiskShare();
        $pool = $m->bytes('innodb_buffer_pool_size');

        return [
            [__('Reads served from memory'), $hit === null ? '—' : Num::percent($hit, 1), __('Target: above :target%', ['target' => (int) self::HIT_TARGET]), $hit !== null && $hit < self::HIT_TARGET ? 'warn' : ''],
            [__('Data and index size'), Bytes::format($m->dataBytes()), __('InnoDB buffer pool :size', ['size' => Bytes::format($pool)]), $m->dataBytes() > $pool ? 'warn' : ''],
            [__('Temporary tables on disk'), $tmp === null ? '—' : Num::percent($tmp), __(':count tables a day', ['count' => Num::format($m->perDay('Created_tmp_disk_tables'))]), $tmp !== null && $tmp > self::TMP_DISK_LIMIT ? 'warn' : ''],
            [__('Most connections at once'), Num::format($m->int('Max_used_connections')).' / '.Num::format($m->varInt('max_connections')),
                $m->maxConnectionsTight() ? __('Close to the limit') : __('Since the server started; enough'), $m->maxConnectionsTight() ? 'warn' : ''],
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $fine
     * @return array<string, mixed>|null
     */
    private function suggestBufferPool(Measured $m, array &$fine): ?array
    {
        $current = $m->bytes('innodb_buffer_pool_size') >> 20;
        $data = $m->dataBytes() >> 20;
        $target = max(128, self::roundUp((int) ceil($data * 1.3), 128));
        $hit = $m->hitRatio();
        if ($target <= $current * 1.1 || ($hit !== null && $hit >= 99.9 && $data <= $current)) {
            $fine[] = [__('InnoDB cache'), 'innodb_buffer_pool_size', Bytes::format($current << 20),
                __('All data (:data) fits in the buffer pool.', ['data' => Bytes::format($data << 20)])];

            return null;
        }

        return [
            'title' => __('Enlarge the InnoDB buffer pool'),
            'title_key' => 'Enlarge the InnoDB buffer pool',
            'setting' => 'innodb_buffer_pool_size',
            'target' => $target,
            'range' => [max($current + 128, self::roundUp((int) ($target * 0.75), 128)), self::roundUp((int) ($target * 1.5), 128)],
            'values' => ['innodb_buffer_pool_mb' => $target],
            'from_label' => Bytes::format($current << 20),
            'to_label' => Bytes::format($target << 20),
            'from_raw' => 'mb:'.$current,
            'to_raw' => 'mb:'.$target,
            'memory_mb' => $target - $current,
            'measure' => __('read hit rate :hit · data :data', ['hit' => $hit === null ? '—' : Num::percent($hit, 1), 'data' => Bytes::format($data << 20)]),
            'why' => __('Data and indexes (:data) are larger than the InnoDB buffer pool (:pool); :miss of reads come from disk. Suggested: data size × 1.3, within the memory budget.', [
                'data' => Bytes::format($data << 20), 'pool' => Bytes::format($current << 20), 'miss' => $hit === null ? '—' : Num::percent(100 - $hit, 1)]),
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $fine
     * @return array<string, mixed>|null
     */
    private function suggestTmpTable(Measured $m, array &$fine): ?array
    {
        $current = min($m->bytes('tmp_table_size'), $m->bytes('max_heap_table_size')) >> 20;
        $share = $m->tmpDiskShare();
        if ($share === null || $m->delta('Created_tmp_tables') < 100) {
            return null;
        }
        if ($share <= self::TMP_DISK_LIMIT || $current >= 256) {
            $fine[] = [__('Temporary tables'), 'tmp_table_size', Bytes::format($current << 20),
                __(':share of temporary tables are written to disk.', ['share' => Num::percent($share)])];

            return null;
        }
        $target = $current < 64 ? 64 : min(256, $current * 2);

        return [
            'title' => __('Give temporary tables more memory'),
            'title_key' => 'Give temporary tables more memory',
            'setting' => 'tmp_table_size, max_heap_table_size',
            'target' => $target,
            'range' => [min(256, $current + 16), 256],
            'values' => ['tmp_table_mb' => $target],
            'from_label' => Bytes::format($current << 20),
            'to_label' => Bytes::format($target << 20),
            'from_raw' => 'mb:'.$current,
            'to_raw' => 'mb:'.$target,
            // 同时容纳两个此类表所需的空间。
            'memory_mb' => 2 * ($target - $current),
            'measure' => __(':disk of :all temporary tables went to disk', ['disk' => Num::format($m->delta('Created_tmp_disk_tables')), 'all' => Num::format($m->delta('Created_tmp_tables'))]),
            'why' => __(':share of temporary tables are written to disk (threshold 25%). Suggested: :size, both settings together.', ['share' => Num::percent($share), 'size' => Bytes::format($target << 20)]),
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $fine
     * @return array<string, mixed>|null
     */
    private function suggestMaxConnections(Measured $m, array &$fine): ?array
    {
        $current = $m->varInt('max_connections');
        $used = $m->int('Max_used_connections');
        if (! $m->maxConnectionsTight()) {
            $fine[] = [__('Connection limit'), 'max_connections', Num::format($current),
                __('At most :used connections were used since the server started, with no "Too many connections" errors.', ['used' => Num::format($used)])];

            return null;
        }
        $target = min(2000, self::roundUp((int) ceil(max($used, $current) * 1.5), 50));

        return [
            'title' => __('Raise the connection limit'),
            'title_key' => 'Raise the connection limit',
            'setting' => 'max_connections',
            'target' => $target,
            'range' => [$current + 10, min(2000, $current * 3)],
            'values' => ['max_connections' => $target],
            'from_label' => Num::format($current),
            'to_label' => Num::format($target),
            'from_raw' => 'num:'.$current,
            'to_raw' => 'num:'.$target,
            'memory_mb' => (int) ceil(($target - $current) * $m->perConnectionMB()),
            'measure' => __('at most :used connections · refused :errors times', ['used' => Num::format($used), 'errors' => Num::format($m->delta('Connection_errors_max_connections'))]),
            'why' => __('The connections in use came close to the limit, or connections were refused because of it. Every connection takes a share of the memory budget.'),
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $fine
     * @return array<string, mixed>|null
     */
    private function suggestTableOpenCache(Measured $m, array &$fine): ?array
    {
        $current = $m->varInt('table_open_cache');
        $perHour = $m->hours > 0 ? $m->delta('Opened_tables') / $m->hours : 0;
        if ($perHour <= 100 || $current >= 100000) {
            $fine[] = [__('Table cache'), 'table_open_cache', Num::format($current),
                __(':count tables are opened per hour; enough.', ['count' => Num::format((int) round($perHour))])];

            return null;
        }
        $target = min(100000, max($current * 2, self::roundUp($m->int('tables') * 2, 1000)));

        return [
            'title' => __('Enlarge the table cache'),
            'title_key' => 'Enlarge the table cache',
            'setting' => 'table_open_cache',
            'target' => $target,
            'range' => [$current + 1000, min(100000, $target * 2)],
            'values' => ['table_open_cache' => $target],
            'from_label' => Num::format($current),
            'to_label' => Num::format($target),
            'from_raw' => 'num:'.$current,
            'to_raw' => 'num:'.$target,
            'memory_mb' => (int) ceil(($target - $current) / 1000 * 4),
            'measure' => __(':count tables opened per hour', ['count' => Num::format((int) round($perHour))]),
            'why' => __('Tables are reopened :count times an hour because the cache is full. Suggested: twice the number of tables.', ['count' => Num::format((int) round($perHour))]),
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $fine
     * @return array<string, mixed>|null
     */
    private function suggestIoCapacity(Measured $m, array &$fine): ?array
    {
        $current = $m->varInt('innodb_io_capacity');
        $disk = (string) ($m->latest['disk'] ?? '');
        $target = ['nvme' => 2000, 'ssd' => 1000][$disk] ?? null;
        $name = ['nvme' => 'NVMe SSD', 'ssd' => 'SSD', 'hdd' => __('spinning disk')][$disk] ?? null;
        if ($target === null || $current >= $target / 2) {
            if ($name !== null) {
                $fine[] = [__('Disk write capacity'), 'innodb_io_capacity', Num::format($current), __('Disk: :disk; fine.', ['disk' => $name])];
            }

            return null;
        }

        return [
            'title' => __('Match the write capacity to the disk'),
            'title_key' => 'Match the write capacity to the disk',
            'setting' => 'innodb_io_capacity',
            'target' => $target,
            'range' => [(int) ($target / 2), $target * 2],
            'values' => ['innodb_io_capacity' => $target],
            'from_label' => Num::format($current),
            'to_label' => Num::format($target),
            'from_raw' => 'num:'.$current,
            'to_raw' => 'num:'.$target,
            'memory_mb' => 0,
            'measure' => __('disk: :disk', ['disk' => $name]),
            'why' => __('The disk is :disk; :current is meant for spinning disks. For :disk, :target is recommended.', ['disk' => $name, 'current' => Num::format($current), 'target' => Num::format($target)]),
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $fine
     * @return array<string, mixed>|null
     */
    private function suggestSlowLog(Measured $m, array &$fine): ?array
    {
        if (strtoupper($m->var('slow_query_log', 'OFF')) === 'ON' || $m->var('slow_query_log') === '1') {
            $fine[] = [__('Slow query log'), 'slow_query_log', __('on'), __('Queries slower than :seconds seconds are logged.', ['seconds' => Num::format((float) $m->var('long_query_time', '10'))])];

            return null;
        }

        return [
            'title' => __('Turn on the slow query log'),
            'title_key' => 'Turn on the slow query log',
            'setting' => 'slow_query_log, long_query_time',
            'target' => 1,
            'range' => [1, 10],
            'values' => ['slow_query_log' => true, 'long_query_time' => 1],
            'from_label' => __('off'),
            'to_label' => __('on, :seconds s', ['seconds' => 1]),
            'from_raw' => 'off',
            'to_raw' => 'on:1',
            'memory_mb' => 0,
            'measure' => __('only statement summaries are visible now'),
            'why' => __('Queries slower than 1 second are written to a log; the log is rotated daily and kept for 7 days.'),
        ];
    }

    /**
     * 在其区间内改取另一个值的建议。
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function retarget(Measured $m, array $s, int $value): array
    {
        $old = $s['target'];
        $s['target'] = $value;
        switch ($s['key']) {
            case 'buffer_pool':
                $value = self::roundUp($value, 128);
                $s['target'] = $value;
                $s['values'] = ['innodb_buffer_pool_mb' => $value];
                $s['to_label'] = Bytes::format($value << 20);
                $s['to_raw'] = 'mb:'.$value;
                $s['memory_mb'] += $value - $old;
                break;
            case 'tmp_table':
                $s['values'] = ['tmp_table_mb' => $value];
                $s['to_label'] = Bytes::format($value << 20);
                $s['to_raw'] = 'mb:'.$value;
                $s['memory_mb'] += 2 * ($value - $old);
                break;
            case 'max_connections':
                $s['values'] = ['max_connections' => $value];
                $s['to_label'] = Num::format($value);
                $s['to_raw'] = 'num:'.$value;
                $s['memory_mb'] += (int) ceil(($value - $old) * $m->perConnectionMB());
                break;
            case 'table_open_cache':
                $s['values'] = ['table_open_cache' => $value];
                $s['to_label'] = Num::format($value);
                $s['to_raw'] = 'num:'.$value;
                break;
            case 'io_capacity':
                $s['values'] = ['innodb_io_capacity' => $value];
                $s['to_label'] = Num::format($value);
                $s['to_raw'] = 'num:'.$value;
                break;
            case 'slow_log':
                $s['values'] = ['slow_query_log' => true, 'long_query_time' => $value];
                $s['to_label'] = __('on, :seconds s', ['seconds' => $value]);
                $s['to_raw'] = 'on:'.$value;
                break;
        }
        $s['memory_mb'] = max(0, $s['memory_mb']);

        return $s;
    }

    /**
     * 按其存储形式（"mb:4096"、"num:2000"、"off"、"on:1"）
     * 返回读者语言中可读的值。
     */
    public static function label(?string $raw): string
    {
        return Labels::read($raw);
    }

    public static function roundUp(int $value, int $step): int
    {
        return (int) (ceil($value / $step) * $step);
    }
}
