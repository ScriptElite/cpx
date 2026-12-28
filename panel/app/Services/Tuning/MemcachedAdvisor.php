<?php

namespace App\Services\Tuning;

use App\Models\TuningSample;
use App\Support\Bytes;
use App\Support\Num;

/**
 * 根据两次测量为 Memcached 提出建议：当它已满并为了腾出空间而逐出条目时增加内存，
 * 当它停止接受连接时增加连接数。Memcached 重启后缓存为空，
 * 因此这些建议最好留到维护窗口执行。
 */
class MemcachedAdvisor extends ServiceAdvisor
{
    public const FIELDS = ['memcached_memory' => 'memory_mb', 'memcached_connections' => 'max_connections'];

    public const MEMORY_STEPS = [128, 256, 512, 1024, 2048, 4096, 8192];

    public function analyze(TuningSample $latest, ?TuningSample $since, MemoryBudget $budget, array $ai = []): array
    {
        $d = $latest->data;
        $then = $since?->data;
        $mb = (int) ($d['memcached_mb'] ?? 64);
        $limit = (int) ($d['stats']['limit_maxbytes'] ?? ($mb << 20));
        $bytes = (int) ($d['stats']['bytes'] ?? 0);
        $full = $limit > 0 ? 100 * $bytes / $limit : 0.0;
        $evicted = self::delta($d, $then, 'stats.evictions');
        $refused = self::delta($d, $then, 'stats.listen_disabled_num');
        $hits = self::delta($d, $then, 'stats.get_hits');
        $misses = self::delta($d, $then, 'stats.get_misses');
        $ratio = $hits + $misses >= 1000 ? 100 * $hits / ($hits + $misses) : null;
        $conns = (int) ($d['max_connections'] ?? 1024);

        $out = ['measured' => true, 'hours' => self::hours($latest, $since), 'suggestions' => [], 'fine' => [], 'notice' => null, 'cells' => [
            [__('Fill'), Num::percent($full), Bytes::format($bytes).' / '.Bytes::format($limit), $full >= 90 ? 'warn' : ''],
            [__('Evicted to make room'), Num::format($evicted), __('Entries thrown out because it was full'), $evicted > 0 ? 'warn' : ''],
            [__('Hits'), $ratio === null ? '—' : Num::percent($ratio, 1), __('Found / asked for'), ''],
            [__('Open connections'), Num::format((int) ($d['stats']['curr_connections'] ?? 0)).' / '.Num::format($conns), $refused > 0 ? __('new connections refused :n times', ['n' => Num::format($refused)]) : __('Open now / at most'), $refused > 0 ? 'warn' : ''],
        ]];
        $found = [];

        if ($evicted > 0 && $full >= 90) {
            $target = PhpAdvisor::step(self::MEMORY_STEPS, $mb * 2);
            $found[] = [
                'key' => 'memcached_memory',
                'title' => __('Grow Memcached\'s memory'),
                'title_key' => 'Grow Memcached\'s memory',
                'setting' => '-m',
                'target' => $target,
                'range' => [$mb + 32, max($target, $mb * 4)],
                'value_path' => 'memory_mb', 'memory_per' => 1,
                'values' => ['memory_mb' => $target],
                'from_label' => Bytes::format($mb << 20), 'to_label' => Bytes::format($target << 20), 'from_raw' => 'mb:'.$mb, 'to_raw' => 'mb:'.$target,
                'memory_mb' => $target - $mb,
                'disruption' => 'restart',
                'measure' => __(':share full · :n entries evicted', ['share' => Num::percent($full), 'n' => Num::format($evicted)]),
                'why' => __('Memcached is full and threw out :n entries to make room for new ones; sites compute that data again. Memcached restarts with an empty cache.', ['n' => Num::format($evicted)]),
            ];
        } else {
            $out['fine'][] = [__('Memcached memory'), '-m', Bytes::format($mb << 20), __(':share full; nothing was evicted.', ['share' => Num::percent($full)])];
        }

        if ($refused > 0 && $conns < 65536) {
            $target = min(65536, $conns * 2);
            $found[] = [
                'key' => 'memcached_connections',
                'title' => __('Raise Memcached\'s connection limit'),
                'title_key' => 'Raise Memcached\'s connection limit',
                'setting' => '-c',
                'target' => $target,
                'values' => ['max_connections' => $target],
                'from_label' => Num::format($conns), 'to_label' => Num::format($target), 'from_raw' => 'num:'.$conns, 'to_raw' => 'num:'.$target,
                'memory_mb' => 0,
                'disruption' => 'restart',
                'measure' => __('connections refused :n times', ['n' => Num::format($refused)]),
                'why' => __('Memcached hit its connection limit and stopped accepting new connections for a while; sites could not reach the cache then.'),
            ];
        }

        return $this->finish($out, $found, $budget, $ai);
    }
}
