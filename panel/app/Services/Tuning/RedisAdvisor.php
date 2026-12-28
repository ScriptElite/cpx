<?php

namespace App\Services\Tuning;

use App\Models\LaravelApp;
use App\Models\TuningSample;
use App\Support\Bytes;
use App\Support\Num;

/**
 * 为站点自有的 Redis 实例提出建议（每个 Laravel 应用一个，
 * maxmemory-policy noeviction）：当某个实例接近其内存上限，或因为已满而拒绝写入时，
 * 提高其上限。运行中的实例会立即采用新上限；不会重启任何服务。
 */
class RedisAdvisor extends ServiceAdvisor
{
    public const STEPS = [64, 96, 128, 192, 256, 384, 512, 768, 1024, 1536, 2048, 3072, 4096, 6144, 8192];

    /** 占用超过此比例时值得扩容。 */
    public const FULL = 80.0;

    public function analyze(TuningSample $latest, ?TuningSample $since, MemoryBudget $budget, array $ai = []): array
    {
        $instances = (array) ($latest->data['instances'] ?? []);
        $before = collect((array) ($since?->data['instances'] ?? []))->keyBy('domain');
        $apps = LaravelApp::with('site')->whereNotNull('redis_port')->get()->keyBy(fn ($a) => $a->site?->domain);
        $read = array_filter($instances, fn ($i) => $i['read'] ?? false);
        $fullest = null;
        $refused = 0;
        foreach ($read as $i) {
            $share = ($i['max_memory_mb'] ?? 0) > 0 ? 100 * (float) $i['used_mb'] / (int) $i['max_memory_mb'] : 0;
            $fullest = max($fullest ?? 0, $share);
            $refused += self::delta($i, $before[$i['domain']] ?? null, 'oom_errors');
        }
        $out = ['measured' => true, 'hours' => self::hours($latest, $since), 'suggestions' => [], 'fine' => [], 'notice' => null, 'cells' => [
            [__('Site Redis'), Num::format(count($read)).' / '.Num::format(count($instances)), __('Readable / all'), count($read) < count($instances) ? 'warn' : ''],
            [__('Fullest'), $fullest === null ? '—' : Num::percent($fullest), __('Of the memory limit'), $fullest !== null && $fullest >= self::FULL ? 'warn' : ''],
            [__('Refused writes'), Num::format($refused), __('Because it was full'), $refused > 0 ? 'warn' : ''],
            [__('Total limit'), Bytes::format(array_sum(array_map(fn ($i) => (int) ($i['max_memory_mb'] ?? 0), $instances)) << 20), __('All sites\' Redis instances'), ''],
        ]];
        $unread = array_values(array_filter($instances, fn ($i) => ! ($i['read'] ?? false)));
        if ($unread !== []) {
            $out['notice'] = __('The Redis of :domain could not be read: :error', ['domain' => $unread[0]['domain'], 'error' => $unread[0]['error'] ?? '—']);
        }
        $found = [];
        $calm = 0;
        foreach ($read as $i) {
            $app = $apps[$i['domain']] ?? null;
            $cur = (int) ($i['max_memory_mb'] ?? 0);
            if ($app === null || $cur <= 0) {
                continue;
            }
            $used = (float) $i['used_mb'];
            $peak = max($used, (float) ($i['peak_mb'] ?? 0));
            $oom = self::delta($i, $before[$i['domain']] ?? null, 'oom_errors');
            if ($oom === 0 && $used < self::FULL / 100 * $cur && $peak < 0.9 * $cur) {
                $calm++;

                continue;
            }
            if ($cur >= 8192) {
                continue;
            }
            $target = PhpAdvisor::step(self::STEPS, max($cur + 1, (int) ceil($peak * 1.5)));
            $found[] = [
                'key' => 'redis_memory:'.$app->id,
                'site' => $i['domain'],
                'title' => __('Grow the Redis memory of :domain', ['domain' => $i['domain']]),
                'title_key' => 'Grow the Redis memory',
                'setting' => 'maxmemory · '.$i['domain'],
                'target' => $target,
                'range' => [$cur + 16, min(8192, max($target, $cur * 4))],
                'value_path' => 'max_memory_mb', 'memory_per' => 1,
                'values' => ['app' => $app->id, 'max_memory_mb' => $target],
                'from_label' => Bytes::format($cur << 20), 'to_label' => Bytes::format($target << 20), 'from_raw' => 'mb:'.$cur, 'to_raw' => 'mb:'.$target,
                'memory_mb' => $target - $cur,
                'disruption' => 'none',
                'measure' => $oom > 0
                    ? __(':n writes refused', ['n' => Num::format($oom)])
                    : __(':used in use · at most :peak', ['used' => Bytes::format((int) ($used * 1048576)), 'peak' => Bytes::format((int) ($peak * 1048576))]),
                'why' => $oom > 0
                    ? __('The Redis of :domain filled up and refused :n writes: cache entries, sessions or queue jobs could not be written then. Suggested: 1.5 × the highest use.', ['domain' => $i['domain'], 'n' => Num::format($oom)])
                    : __('The Redis of :domain came close to its limit (:peak / :limit). When full it refuses writes: cache entries, sessions and queue jobs cannot be written. Suggested: 1.5 × the highest use.', [
                        'domain' => $i['domain'], 'peak' => Bytes::format((int) ($peak * 1048576)), 'limit' => Bytes::format($cur << 20)]),
            ];
        }
        if ($calm > 0) {
            $out['fine'][] = [__('Site Redis instances'), 'maxmemory', __(':count site|:count sites', ['count' => $calm]), __('These sites\' Redis instances have room.')];
        }

        return $this->finish($out, $found, $budget, $ai);
    }
}
