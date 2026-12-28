<?php

namespace App\Services\Laravel;

/**
 * 按 Composer 约束校验 PHP 版本，例如 "^8.3"、">=8.2 <8.5" 或
 * "^8.2|^8.3"，这正是 composer.json 所要求的形式。
 */
final class PhpConstraint
{
    /**
     * $version（如 8.4）是否满足 $constraint；无法解析该约束时返回
     * null，此时调用方不给出结论。
     */
    public static function allows(string $constraint, string $version): ?bool
    {
        $constraint = trim($constraint);
        if ($constraint === '' || $constraint === '*') {
            return true;
        }
        $v = self::parse($version);
        if ($v === null) {
            return null;
        }
        $any = false;
        foreach (preg_split('/\s*\|\|?\s*/', $constraint) as $alternative) {
            $all = true;
            foreach (preg_split('/\s*,\s*|\s+/', trim($alternative)) as $part) {
                $ok = self::matches($part, $v);
                if ($ok === null) {
                    return null;
                }
                $all = $all && $ok;
            }
            $any = $any || $all;
        }

        return $any;
    }

    /**
     * @param  array{int, int, int}  $v
     */
    private static function matches(string $part, array $v): ?bool
    {
        if ($part === '' || $part === '*') {
            return true;
        }
        if (! preg_match('/^(\^|~|>=|<=|>|<|==|=|!=)?\s*v?(\d+(?:\.(?:\d+|\*|x))*)$/i', $part, $m)) {
            return null;
        }
        $op = $m[1] ?? '';
        $raw = $m[2];
        $min = self::parse(str_replace(['*', 'x', 'X'], '0', $raw));
        if ($min === null) {
            return null;
        }
        $digits = count(explode('.', $raw));
        $wildcard = str_contains($raw, '*') || stripos($raw, 'x') !== false;

        return match (true) {
            $op === '^' => self::cmp($v, $min) >= 0 && $v[0] === $min[0],
            $op === '~' => self::cmp($v, $min) >= 0 && ($digits <= 2 ? $v[0] === $min[0] : $v[0] === $min[0] && $v[1] === $min[1]),
            $op === '>=' => self::cmp($v, $min) >= 0,
            $op === '>' => self::cmp($v, $min) > 0,
            $op === '<=' => self::cmp($v, $min) <= 0,
            $op === '<' => self::cmp($v, $min) < 0,
            $op === '!=' => self::cmp($v, $min) !== 0,
            // "8.3" 或 "8.3.*" 表示该次版本系列。
            default => $digits <= 2 || $wildcard
                ? array_slice($v, 0, $digits - ($wildcard ? 1 : 0)) === array_slice($min, 0, $digits - ($wildcard ? 1 : 0))
                : self::cmp($v, $min) === 0,
        };
    }

    /**
     * @return array{int, int, int}|null
     */
    private static function parse(string $version): ?array
    {
        if (! preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $version, $m)) {
            return null;
        }

        return [(int) $m[1], (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
    }

    /**
     * @param  array{int, int, int}  $a
     * @param  array{int, int, int}  $b
     */
    private static function cmp(array $a, array $b): int
    {
        return $a <=> $b;
    }
}
