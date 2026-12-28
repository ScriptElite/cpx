<?php

namespace App\Services\Security;

/**
 * 一组地址和前缀，可快速回答两个问题：哪条记录与给定地址或前缀重叠，
 * 以及哪条记录完整包含它。每个条目以首地址和末地址按顺序保存，
 * 因此粘贴的一千行只需对数千个封禁条记录做少量步骤的检查，
 * 而不是逐条检查。
 *
 * 条目按 IpBlocks::normalize() 写入的形式保存。IPv4 与 IPv6 不会相交。
 */
final class AddressRanges
{
    /** @var array<int, list<array{0: string, 1: string, 2: string}>> 按地址字节数（4 或 16）分组：首地址、末地址、原始写法；按首地址排序 */
    private array $entries = [4 => [], 16 => []];

    /** @var array<int, list<string>> 截至每个条目的最大末地址，因为条目之间可能相互包含 */
    private array $reach = [4 => [], 16 => []];

    /**
     * @param  iterable<string>  $addresses  不是地址或前缀的内容会被忽略
     */
    public static function of(iterable $addresses): self
    {
        $set = new self;
        foreach ($addresses as $address) {
            $bounds = self::bounds((string) $address);
            if ($bounds !== null) {
                $set->entries[strlen($bounds[0])][] = [$bounds[0], $bounds[1], (string) $address];
            }
        }
        foreach ($set->entries as $family => $entries) {
            usort($entries, fn (array $a, array $b) => strcmp($a[0], $b[0]));
            $set->entries[$family] = $entries;
            $set->reachFrom($family, 0);
        }

        return $set;
    }

    public function add(string $address): void
    {
        $bounds = self::bounds($address);
        if ($bounds === null) {
            return;
        }
        $family = strlen($bounds[0]);
        $at = $this->after($family, $bounds[0]) + 1;
        array_splice($this->entries[$family], $at, 0, [[$bounds[0], $bounds[1], $address]]);
        $this->reachFrom($family, $at);
    }

    public function count(): int
    {
        return count($this->entries[4]) + count($this->entries[16]);
    }

    /**
     * 与 $address 至少共享一个地址的条目，按原始写法返回；没有则为 null。
     * 即条目本身就是 $address 时不计算在内。
     */
    public function overlapping(string $address): ?string
    {
        $bounds = self::bounds($address);
        if ($bounds === null) {
            return null;
        }
        [$first, $last] = $bounds;
        $family = strlen($first);
        // 起始地址不晚于 $address 末地址的条目，最近的优先。
        for ($i = $this->after($family, $last); $i >= 0 && strcmp($this->reach[$family][$i], $first) >= 0; $i--) {
            $entry = $this->entries[$family][$i];
            if (strcmp($entry[1], $first) >= 0 && $entry[2] !== $address) {
                return $entry[2];
            }
        }

        return null;
    }

    /**
     * 完整包含 $address 的条目（同一条目也计入），按原始写法返回；
     * 没有则为 null。
     */
    public function covering(string $address): ?string
    {
        $bounds = self::bounds($address);
        if ($bounds === null) {
            return null;
        }
        [$first, $last] = $bounds;
        $family = strlen($first);
        for ($i = $this->after($family, $first); $i >= 0 && strcmp($this->reach[$family][$i], $last) >= 0; $i--) {
            if (strcmp($this->entries[$family][$i][1], $last) >= 0) {
                return $this->entries[$family][$i][2];
            }
        }

        return null;
    }

    /**
     * 起始地址不晚于 $point 的最后一个条目的下标；若所有条目都起始于其后，
     * 则为 -1。
     */
    private function after(int $family, string $point): int
    {
        $entries = $this->entries[$family];
        $low = 0;
        $high = count($entries) - 1;
        $found = -1;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            if (strcmp($entries[$mid][0], $point) <= 0) {
                $found = $mid;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return $found;
    }

    private function reachFrom(int $family, int $from): void
    {
        $reach = $from > 0 ? $this->reach[$family][$from - 1] : '';
        $this->reach[$family] = array_slice($this->reach[$family], 0, $from);
        for ($i = $from, $n = count($this->entries[$family]); $i < $n; $i++) {
            $last = $this->entries[$family][$i][1];
            $reach = strcmp($last, $reach) > 0 ? $last : $reach;
            $this->reach[$family][] = $reach;
        }
    }

    /**
     * 地址或前缀的首地址和末地址，以字节表示。
     *
     * @return array{0: string, 1: string}|null
     */
    private static function bounds(string $address): ?array
    {
        [$base, $bits] = array_pad(explode('/', $address, 2), 2, null);
        $packed = $base === '' ? false : @inet_pton($base);
        if ($packed === false) {
            return null;
        }
        $size = strlen($packed) * 8;
        $bits = $bits === null ? $size : (int) $bits;
        if ($bits < 0 || $bits > $size) {
            return null;
        }
        $first = '';
        $last = '';
        foreach (str_split($packed) as $i => $byte) {
            $keep = max(0, min(8, $bits - $i * 8));
            $mask = (0xFF << (8 - $keep)) & 0xFF;
            $first .= chr(ord($byte) & $mask);
            $last .= chr(ord($byte) | (~$mask & 0xFF));
        }

        return [$first, $last];
    }
}
