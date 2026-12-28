<?php

namespace App\Services\Tuning;

use App\Models\TuningSample;
use App\Support\Num;

/**
 * 根据错误日志和限制为 Nginx 提出建议：当日志显示 "worker_connections are not enough"
 * （或某个 worker 占用了其中大部分连接）时增加每个 worker 的连接数；
 * 当显示 "Too many open files" 时提高打开文件数上限；
 * 以及为每个 CPU 核心分配一个 worker。这些值会写入 Nginx 的设置
 * （与 服务 → Nginx → 设置 保存的方式相同）；Nginx 会重载，现有连接会正常结束。
 */
class NginxAdvisor extends ServiceAdvisor
{
    public const FIELDS = ['nginx_connections' => 'worker_connections', 'nginx_nofile' => 'worker_rlimit_nofile', 'nginx_workers' => 'worker_processes'];

    public const CONNECTION_STEPS = [1024, 2048, 4096, 8192, 16384, 32768, 65535];

    public const FILE_STEPS = [8192, 16384, 32768, 65536, 131072, 262144];

    protected string $part = 'system';

    public function analyze(TuningSample $latest, ?TuningSample $since, MemoryBudget $budget, array $ai = []): array
    {
        $d = $latest->data;
        $wc = (int) ($d['worker_connections'] ?? 768);
        $workers = max(1, (int) ($d['workers'] ?? 1));
        $cpus = (int) ($d['cpus'] ?? 0);
        $files = (int) ($d['worker_rlimit_nofile'] ?? 0) ?: (int) ($d['file_limit'] ?? 0);
        $notEnough = (int) ($d['not_enough'] ?? 0);
        $tooMany = (int) ($d['too_many_files'] ?? 0);
        $sockets = (int) ($d['sockets'] ?? 0);
        $out = ['measured' => true, 'hours' => 7 * 24, 'suggestions' => [], 'fine' => [], 'notice' => null, 'cells' => [
            [__('Worker processes'), Num::format($workers), __(':cpus cores · :value', ['cpus' => $cpus ?: '—', 'value' => (string) ($d['worker_processes'] ?? 'auto')]), ''],
            [__('Connections per worker'), Num::format($wc), __(':total connections in all', ['total' => Num::format($wc * $workers)]), ''],
            [__('Out of connections'), Num::format($notEnough), __('Last 7 days; :n in the last 24 hours', ['n' => Num::format((int) ($d['not_enough_day'] ?? 0))]), $notEnough > 0 ? 'warn' : ''],
            [__('Open files limit'), $files > 0 ? Num::format($files) : '—', $tooMany > 0 ? __(':n times "too many open files"', ['n' => Num::format($tooMany)]) : __('Per worker'), $tooMany > 0 ? 'warn' : ''],
        ]];
        $found = [];

        if ($notEnough > 0 || ($wc > 0 && $sockets >= 0.8 * $wc)) {
            $target = PhpAdvisor::step(self::CONNECTION_STEPS, max($wc + 1, $wc * 2));
            $values = ['worker_connections' => $target];
            $setting = 'worker_connections';
            if ($files > 0 && $files < 2 * $target) {
                $values['worker_rlimit_nofile'] = PhpAdvisor::step(self::FILE_STEPS, 2 * $target);
                $setting .= ', worker_rlimit_nofile';
            }
            $found[] = [
                'key' => 'nginx_connections',
                'title' => __('Raise Nginx\'s connection limit'),
                'title_key' => 'Raise Nginx\'s connection limit',
                'setting' => $setting,
                'target' => $target,
                'values' => $values,
                'from_label' => Num::format($wc), 'to_label' => Num::format($target), 'from_raw' => 'num:'.$wc, 'to_raw' => 'num:'.$target,
                'memory_mb' => 0,
                'measure' => $notEnough > 0
                    ? __(':n "worker_connections are not enough" errors in 7 days', ['n' => Num::format($notEnough)])
                    : __(':n open connections in one worker', ['n' => Num::format($sockets)]),
                'why' => ($notEnough > 0
                    ? __('Nginx\'s connection limit was reached :n times in the last 7 days; new visitors could not connect then. The limit doubles; a connection needs a few KB of memory.', ['n' => Num::format($notEnough)])
                    : __('An Nginx worker uses most of its limit; at a busy moment new visitors cannot connect. The limit doubles.'))
                    .(isset($values['worker_rlimit_nofile']) ? ' '.__('The workers\' open files limit becomes :files too.', ['files' => Num::format($values['worker_rlimit_nofile'])]) : ''),
            ];
        } else {
            $out['fine'][] = [__('Connections per worker'), 'worker_connections', Num::format($wc), __('The connection limit was not reached in the last 7 days.')];
        }

        if ($tooMany > 0 && ! isset(($found[0]['values'] ?? [])['worker_rlimit_nofile'])) {
            $target = PhpAdvisor::step(self::FILE_STEPS, max(2 * $wc, 2 * $files, 8192));
            $found[] = [
                'key' => 'nginx_nofile',
                'title' => __('Raise Nginx\'s open files limit'),
                'title_key' => 'Raise Nginx\'s open files limit',
                'setting' => 'worker_rlimit_nofile',
                'target' => $target,
                'values' => ['worker_rlimit_nofile' => $target],
                'from_label' => $files > 0 ? Num::format($files) : '—', 'to_label' => Num::format($target), 'from_raw' => 'num:'.$files, 'to_raw' => 'num:'.$target,
                'memory_mb' => 0,
                'measure' => __(':n "Too many open files" errors in 7 days', ['n' => Num::format($tooMany)]),
                'why' => __('Nginx workers hit their open files limit (every connection and log file is a file); requests were refused then.'),
            ];
        }

        $configured = (string) ($d['worker_processes'] ?? 'auto');
        if (ctype_digit($configured) && $cpus > (int) $configured) {
            $found[] = [
                'key' => 'nginx_workers',
                'title' => __('Give every core an Nginx worker'),
                'title_key' => 'Give every core an Nginx worker',
                'setting' => 'worker_processes',
                'target' => 0,
                'values' => ['worker_processes' => 'auto'],
                'from_label' => $configured, 'to_label' => 'auto', 'from_raw' => 'text:'.$configured, 'to_raw' => 'text:auto',
                'memory_mb' => 0,
                'measure' => __(':workers workers, :cpus cores', ['workers' => $configured, 'cpus' => $cpus]),
                'why' => __('The server has :cpus cores but Nginx runs :workers workers; "auto" gives every core a worker.', ['cpus' => $cpus, 'workers' => $configured]),
            ];
        } else {
            $out['fine'][] = [__('Worker processes'), 'worker_processes', $configured, __('Every core has a worker.')];
        }

        return $this->finish($out, $found, $budget, $ai);
    }
}
