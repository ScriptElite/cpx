<?php

namespace App\Services\Tuning;

/**
 * 共享此机器的各项服务可以共同占用的内存：操作系统和 Cpx、数据库服务器、
 * 过去 7 天内最繁忙时的 PHP-FPM、Redis 和 Memcached。它们的总和保持在
 * RAM 的一定比例之下（默认为 80%，可修改）；其余部分用于文件缓存。
 * 会超出的建议不会提供应用选项。
 */
class MemoryBudget
{
    /** @var array<string, int> 各建议已预留的 MB 数，按部分分类 */
    private array $reserved = [];

    /**
     * @param  array<string, int>  $parts  各部分占用的 MB：system、mysql、postgresql、php-fpm、cache
     */
    public function __construct(public readonly int $totalMB, public readonly int $percent, public readonly array $parts) {}

    /**
     * @param  array<string, mixed>  $data  一次测量
     */
    public static function from(array $data, int $percent, int $phpPeakMB): self
    {
        $p = (array) ($data['processes_mb'] ?? []);
        $total = (int) ($data['memory_mb'] ?? 0);
        $used = $total - (int) ($data['available_mb'] ?? $total);
        $mysql = (int) ($p['mysql'] ?? 0);
        $pg = (int) ($p['postgresql'] ?? 0);
        $php = (int) ($p['php-fpm'] ?? 0);
        $cache = (int) ($p['redis'] ?? 0) + (int) ($p['memcached'] ?? 0);

        return new self($total, $percent, [
            'system' => max(0, $used - $mysql - $pg - $php - $cache),
            'mysql' => $mysql,
            'postgresql' => $pg,
            'php-fpm' => max($php, $phpPeakMB),
            'cache' => $cache,
        ]);
    }

    public function limitMB(): int
    {
        return intdiv($this->totalMB * $this->percent, 100);
    }

    public function usedMB(): int
    {
        return array_sum($this->parts);
    }

    /** 扣除目前已预留的建议后，仍可供建议使用的空间。 */
    public function roomMB(): int
    {
        return $this->limitMB() - $this->usedMB() - array_sum($this->reserved);
    }

    /**
     * 为某个部分（mysql、php-fpm、cache）的建议预留空间；
     * 能容纳时返回 null，否则返回缺少的 MB 数。
     */
    public function reserve(int $mb, string $part = 'mysql'): ?int
    {
        if ($mb <= 0) {
            return null;
        }
        if ($mb > $this->roomMB()) {
            return $mb - max(0, $this->roomMB());
        }
        $this->reserved[$part] = ($this->reserved[$part] ?? 0) + $mb;

        return null;
    }

    /**
     * @return array{total: int, limit: int, percent: int, now: array<string, int>, after: array<string, int>, used: int, used_after: int}
     */
    public function summary(): array
    {
        $after = $this->parts;
        foreach ($this->reserved as $part => $mb) {
            $after[$part] = ($after[$part] ?? 0) + $mb;
        }

        return [
            'total' => $this->totalMB, 'limit' => $this->limitMB(), 'percent' => $this->percent,
            'now' => $this->parts, 'after' => $after, 'used' => $this->usedMB(), 'used_after' => $this->usedMB() + array_sum($this->reserved),
        ];
    }
}
