<?php

namespace App\Services\Tuning;

use App\Models\TuningSample;
use App\Support\Bytes;
use App\Support\Num;

/**
 * 根据两次测量为客户 PostgreSQL 提出建议：当数据无法全部容纳、读取落到磁盘时
 * 增大 shared_buffers（需要重启，几秒内无连接）；当排序溢出到临时文件时
 * 增大 work_mem；根据机器内存设置 effective_cache_size；以及为查询规划器
 * 设置 SSD 相关代价。这些值会写入 Cpx 为该集群维护的调优文件；
 * PostgreSQL 会重载。
 */
class PostgresAdvisor extends ServiceAdvisor
{
    public const FIELDS = [
        'pg_shared_buffers' => 'shared_buffers_mb', 'pg_work_mem' => 'work_mem_mb', 'pg_effective_cache' => 'effective_cache_size_mb', 'pg_io' => 'random_page_cost',
    ];

    public const BUFFER_STEPS = [256, 384, 512, 768, 1024, 1536, 2048, 3072, 4096, 6144, 8192, 12288, 16384, 24576, 32768];

    /** 从内存读取的块占比低于此值时，说明缓存太小。 */
    public const HIT_TARGET = 99.0;

    /** work_mem 不会提高到超过此值（MB）：每个连接的每次排序都可能占用它。 */
    public const MAX_WORK_MEM = 64;

    protected string $part = 'postgresql';

    public function analyze(TuningSample $latest, ?TuningSample $since, MemoryBudget $budget, array $ai = []): array
    {
        $d = $latest->data;
        $then = $since?->data;
        $set = (array) ($d['settings'] ?? []);
        $ram = (int) ($d['memory_mb'] ?? 0);
        $buffers = (int) ($set['shared_buffers_mb'] ?? 128);
        $dataMB = (int) ((int) ($d['data_bytes'] ?? 0) / 1048576);
        $hit = self::delta($d, $then, 'blocks_hit');
        $read = self::delta($d, $then, 'blocks_read');
        $ratio = $hit + $read >= 10000 ? 100 * $hit / ($hit + $read) : null;
        $tempFiles = self::delta($d, $then, 'temp_files');
        $tempBytes = self::delta($d, $then, 'temp_bytes');
        $backends = (int) ($d['backends'] ?? 0);
        $maxConn = (int) ($set['max_connections'] ?? 100);

        $out = ['measured' => true, 'hours' => self::hours($latest, $since), 'suggestions' => [], 'fine' => [], 'notice' => null, 'cells' => [
            [__('Cache hits'), $ratio === null ? '—' : Num::percent($ratio, 1), __('Target: above :target%', ['target' => 99]), $ratio !== null && $ratio < self::HIT_TARGET ? 'warn' : ''],
            [__('Data / cache'), Bytes::format($dataMB << 20), __('shared_buffers :size', ['size' => Bytes::format($buffers << 20)]), $dataMB > $buffers ? 'warn' : ''],
            [__('Temporary files'), Num::format($tempFiles), $tempFiles > 0 ? Bytes::format($tempBytes) : __('Sorts stay in memory'), $tempFiles > 0 ? 'warn' : ''],
            [__('Open connections'), Num::format($backends).' / '.Num::format($maxConn), __('Open now / at most'), ''],
        ]];
        $found = [];

        // shared_buffers：最多为 RAM 的四分之一，且足以容纳数据。
        $want = min(intdiv($ram, 4), max(256, (int) ceil($dataMB * 1.25)));
        $target = self::stepDown(self::BUFFER_STEPS, $want);
        if ($target !== null && $target >= $buffers * 1.5 && ($dataMB > $buffers || ($ratio !== null && $ratio < self::HIT_TARGET))) {
            $found[] = [
                'key' => 'pg_shared_buffers',
                'title' => __('Grow PostgreSQL\'s cache'),
                'title_key' => 'Grow PostgreSQL\'s cache',
                'setting' => 'shared_buffers',
                'target' => $target,
                'range' => [$buffers + 128, max($target, intdiv($ram, 4))],
                'value_path' => 'shared_buffers_mb', 'memory_per' => 1,
                'values' => ['shared_buffers_mb' => $target],
                'from_label' => Bytes::format($buffers << 20), 'to_label' => Bytes::format($target << 20),
                'from_raw' => 'mb:'.$buffers, 'to_raw' => 'mb:'.$target,
                'memory_mb' => $target - $buffers,
                'disruption' => 'restart',
                'measure' => $ratio === null ? __(':data of data', ['data' => Bytes::format($dataMB << 20)]) : __('hit :ratio · :data of data', ['ratio' => Num::percent($ratio, 1), 'data' => Bytes::format($dataMB << 20)]),
                'why' => __('The databases hold :data, PostgreSQL\'s cache is :size; frequently read data does not stay in memory and reads go to disk. Suggested: 1.25 × the data, at most a quarter of the memory. PostgreSQL restarts: connections drop for a few seconds.', [
                    'data' => Bytes::format($dataMB << 20), 'size' => Bytes::format($buffers << 20)]),
            ];
        } else {
            $out['fine'][] = [__('PostgreSQL cache'), 'shared_buffers', Bytes::format($buffers << 20), $ratio === null
                ? __('Not enough reads to decide.') : __(':ratio of reads come from memory.', ['ratio' => Num::percent($ratio, 1)])];
        }

        $work = (int) ($set['work_mem_mb'] ?? 4);
        if ($tempFiles > 0 && $work < self::MAX_WORK_MEM) {
            $to = min(self::MAX_WORK_MEM, max(8, $work * 2));
            $per = max(4, $backends);
            $found[] = [
                'key' => 'pg_work_mem',
                'title' => __('Grow the sort memory'),
                'title_key' => 'Grow the sort memory',
                'setting' => 'work_mem',
                'target' => $to,
                'range' => [$work + 1, self::MAX_WORK_MEM],
                'value_path' => 'work_mem_mb', 'memory_per' => $per,
                'values' => ['work_mem_mb' => $to],
                'from_label' => Bytes::format($work << 20), 'to_label' => Bytes::format($to << 20),
                'from_raw' => 'mb:'.$work, 'to_raw' => 'mb:'.$to,
                'memory_mb' => ($to - $work) * $per,
                'measure' => __(':n temporary files · :size', ['n' => Num::format($tempFiles), 'size' => Bytes::format($tempBytes)]),
                'why' => __('Queries wrote :n temporary files to disk for sorts and joins (:size). With a bigger work_mem these stay in memory; the memory impact is worked out for the :count connections open now.', [
                    'n' => Num::format($tempFiles), 'size' => Bytes::format($tempBytes), 'count' => Num::format($per)]),
            ];
        } else {
            $out['fine'][] = [__('Sort memory'), 'work_mem', Bytes::format($work << 20), $tempFiles > 0 ? __('At the upper limit.') : __('Queries wrote no temporary files.')];
        }

        $cache = (int) ($set['effective_cache_size_mb'] ?? 4096);
        $half = (int) (round($ram / 2 / 256) * 256);
        if ($half >= 512 && abs($cache - $half) > 0.25 * $half) {
            $found[] = [
                'key' => 'pg_effective_cache',
                'title' => __('Tell the query planner about the memory'),
                'title_key' => 'Tell the query planner about the memory',
                'setting' => 'effective_cache_size',
                'target' => $half,
                'values' => ['effective_cache_size_mb' => $half],
                'from_label' => Bytes::format($cache << 20), 'to_label' => Bytes::format($half << 20),
                'from_raw' => 'mb:'.$cache, 'to_raw' => 'mb:'.$half,
                'memory_mb' => 0,
                'measure' => __('server :ram RAM', ['ram' => Bytes::format($ram << 20)]),
                'why' => __('effective_cache_size allocates no memory; it tells the planner how large the file cache is. Half of the server\'s memory lets it choose plans that use indexes.'),
            ];
        }

        $cost = (string) ($set['random_page_cost'] ?? '4');
        if (in_array($d['disk'] ?? '', ['ssd', 'nvme'], true) && (float) $cost >= 2) {
            $io = (string) ($set['effective_io_concurrency'] ?? '1');
            $found[] = [
                'key' => 'pg_io',
                'title' => __('Tune the planner for SSD'),
                'title_key' => 'Tune the planner for SSD',
                'setting' => 'random_page_cost, effective_io_concurrency',
                'target' => 0,
                'values' => ['random_page_cost' => '1.1', 'effective_io_concurrency' => 200],
                'from_label' => $cost.' · '.$io, 'to_label' => '1.1 · 200', 'from_raw' => 'text:'.$cost.' · '.$io, 'to_raw' => 'text:1.1 · 200',
                'memory_mb' => 0,
                'measure' => __('data on :disk', ['disk' => $d['disk'] === 'nvme' ? 'NVMe' : 'SSD']),
                'why' => __('By default PostgreSQL assumes a spinning disk and counts a random read as 4 times as expensive, so it may read a whole table instead of using an index. On SSD 1.1 is right.'),
            ];
        }

        return $this->finish($out, $found, $budget, $ai);
    }
}
