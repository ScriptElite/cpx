<?php

namespace App\Services\Tuning;

use App\Models\TuningSample;

/**
 * 读取某个 PHP-FPM 版本的两次测量：OPcache 和各站点的进程池的当前值，
 * 以及其间计数器发生的变化。PHP-FPM 重载时会重新开始计数，因此若某个计数器的
 * 起始时间晚于较早的那次测量，则从其自身启动时开始计算。
 */
final class PhpMeasured
{
    /** @var array<string, mixed> */
    public readonly array $latest;

    /** @var array<string, mixed>|null */
    public readonly ?array $since;

    /** 周期长度，以小时计。 */
    public readonly float $hours;

    public function __construct(TuningSample $latest, ?TuningSample $since)
    {
        $this->latest = $latest->data;
        $this->since = $since?->data;
        $start = (int) ($latest->data['opcache']['start_time'] ?? 0);
        $this->hours = $since !== null
            ? max(1 / 60, $since->created_at->diffInSeconds($latest->created_at) / 3600)
            : ($start > 0 ? max(1 / 60, ($latest->created_at->timestamp - $start) / 3600) : 1 / 60);
    }

    /** @return array<string, mixed>|null */
    public function opcache(): ?array
    {
        $o = $this->latest['opcache'] ?? null;

        return is_array($o) ? $o : null;
    }

    /** OPcache 计数器在该周期内的变化量。 */
    public function opcacheDelta(string $name): int
    {
        $now = (int) ($this->latest['opcache'][$name] ?? 0);
        $then = $this->since['opcache'] ?? null;
        if (! is_array($then) || (int) ($then['start_time'] ?? 0) !== (int) ($this->latest['opcache']['start_time'] ?? 0)) {
            return $now;
        }

        return max(0, $now - (int) ($then[$name] ?? 0));
    }

    /** 由 OPcache 提供的脚本占比，以百分比计。 */
    public function hitRatio(): ?float
    {
        $hits = $this->opcacheDelta('hits');
        $all = $hits + $this->opcacheDelta('misses');

        return $all >= 1000 ? 100 * $hits / $all : null;
    }

    /** OPcache 内存的占用占比（已用和浪费），以百分比计。 */
    public function memoryFull(): ?float
    {
        $o = $this->opcache();
        if ($o === null || (int) ($o['memory_mb'] ?? 0) <= 0 || ! ($o['enabled'] ?? false)) {
            return null;
        }

        return min(100.0, 100 * ((float) $o['used_mb'] + (float) $o['wasted_mb']) / (int) $o['memory_mb']);
    }

    /**
     * 各站点的进程池。
     *
     * @return list<array<string, mixed>>
     */
    public function pools(): array
    {
        return array_values(array_filter((array) ($this->latest['pools'] ?? []), fn ($p) => is_array($p) && ($p['domain'] ?? '') !== ''));
    }

    /** 进程池计数器在该周期内的变化量。 */
    public function poolDelta(array $pool, string $name): int
    {
        $now = (int) ($pool[$name] ?? 0);
        foreach ((array) ($this->since['pools'] ?? []) as $then) {
            if (($then['domain'] ?? null) === $pool['domain'] && ($then['read'] ?? false) && (int) ($then['start_time'] ?? 0) === (int) ($pool['start_time'] ?? 0)) {
                return max(0, $now - (int) ($then[$name] ?? 0));
            }
        }

        return $now;
    }

    /** 进程池中单个 worker 占用的内存，以 MB 计。 */
    public static function workerMB(array $pool): float
    {
        $workers = (int) ($pool['workers'] ?? 0);

        return $workers > 0 ? max(8.0, (float) $pool['memory_mb'] / $workers) : 64.0;
    }
}
