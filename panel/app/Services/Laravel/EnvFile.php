<?php

namespace App\Services\Laravel;

/**
 * 以文本方式读取和编辑 .env 文件，保留其注释与顺序，
 * 读取方式与 phpdotenv 相同（不做变量插值）。
 */
final class EnvFile
{
    private const KEY = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /**
     * KEY => 值，按文件中的顺序。
     *
     * @return array<string, string>
     */
    public static function values(string $content): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $content) as $line) {
            $parsed = self::line($line);
            if ($parsed !== null) {
                $out[$parsed[0]] = self::unquote($parsed[1]);
            }
        }

        return $out;
    }

    /**
     * 将 $values 合并进 $content：已存在且在 $values 中的键在原位重写，
     * 已存在但不在 $values 中的键保持原样，新键追加到末尾。
     * 注释、空行和文件的整体顺序都不会被影响。
     *
     * @param  array<string, string>  $values
     */
    public static function apply(string $content, array $values): string
    {
        $lines = $content === '' ? [] : preg_split('/\r?\n/', rtrim($content, "\r\n"));
        $current = self::values($content);
        $out = [];
        $seen = [];
        foreach ($lines as $line) {
            $parsed = self::line($line);
            if ($parsed === null) {
                $out[] = $line;

                continue;
            }
            [$key] = $parsed;
            if (isset($seen[$key])) {
                continue; // 同一文件里重复的键，只保留第一次出现
            }
            $seen[$key] = true;
            if (! array_key_exists($key, $values)) {
                $out[] = $line; // 不在补丁里的键，原样保留

                continue;
            }
            $out[] = $values[$key] === ($current[$key] ?? null) ? $line : $key.'='.self::quote($values[$key]);
        }
        $new = array_diff_key($values, $seen);
        if ($new !== [] && $out !== [] && end($out) !== '') {
            $out[] = '';
        }
        foreach ($new as $key => $value) {
            $out[] = $key.'='.self::quote($value);
        }

        return $out === [] ? '' : implode("\n", $out)."\n";
    }

    public static function isValidKey(string $key): bool
    {
        return (bool) preg_match(self::KEY, $key);
    }

    /**
     * 需要在界面上隐藏的值：密钥、密码、令牌和 DSN。
     */
    public static function isSecret(string $key): bool
    {
        return (bool) preg_match('/(KEY|SECRET|PASSWORD|PASS|TOKEN|DSN|PRIVATE|CREDENTIAL)/', strtoupper($key));
    }

    /**
     * .env.example 中有而 .env 中缺少的键，以及反过来缺少的键。
     *
     * @return array{missing: list<string>, extra: list<string>}
     */
    public static function compare(string $env, ?string $example): array
    {
        if ($example === null) {
            return ['missing' => [], 'extra' => []];
        }
        $have = array_keys(self::values($env));
        $want = array_keys(self::values($example));

        return [
            'missing' => array_values(array_diff($want, $have)),
            'extra' => array_values(array_diff($have, $want)),
        ];
    }

    /**
     * 对两个版本之间的变化作简短描述，用于
     * 历史记录列表。
     */
    public static function summary(string $before, string $after): string
    {
        $old = self::values($before);
        $new = self::values($after);
        $parts = [];
        foreach (['added' => array_diff_key($new, $old), 'removed' => array_diff_key($old, $new)] as $verb => $keys) {
            if ($keys !== []) {
                $parts[] = self::names(array_keys($keys)).' '.$verb;
            }
        }
        $changed = array_keys(array_filter(array_intersect_key($new, $old), fn ($v, $k) => $old[$k] !== $v, ARRAY_FILTER_USE_BOTH));
        if ($changed !== []) {
            $parts[] = __(':changed changed', ['changed' => self::names($changed)]);
        }

        return $parts === [] ? ($before === $after ? __('No changes') : __('Comments or layout changed')) : implode(', ', $parts);
    }

    /**
     * @param  list<string>  $keys
     */
    private static function names(array $keys): string
    {
        return count($keys) > 3 ? __(':keys and :keys2 more variables', ['keys' => implode(', ', array_slice($keys, 0, 3)), 'keys2' => (count($keys) - 3)]) : implode(', ', $keys);
    }

    /**
     * @return array{string, string}|null
     */
    private static function line(string $line): ?array
    {
        $line = trim($line);
        if (str_starts_with($line, 'export ')) {
            $line = ltrim(substr($line, 7));
        }
        if ($line === '' || $line[0] === '#' || ! str_contains($line, '=')) {
            return null;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);

        return self::isValidKey($key) ? [$key, trim($value)] : null;
    }

    public static function unquote(string $v): string
    {
        if (strlen($v) >= 2 && $v[0] === "'" && ($end = strpos($v, "'", 1)) !== false) {
            return substr($v, 1, $end - 1);
        }
        if (strlen($v) >= 2 && $v[0] === '"') {
            $out = '';
            for ($i = 1, $n = strlen($v); $i < $n; $i++) {
                if ($v[$i] === '\\' && $i + 1 < $n) {
                    $next = $v[++$i];
                    $out .= $next === 'n' ? "\n" : $next;
                } elseif ($v[$i] === '"') {
                    return $out;
                } else {
                    $out .= $v[$i];
                }
            }
        }
        if (($hash = strpos($v, ' #')) !== false) {
            $v = rtrim(substr($v, 0, $hash));
        }

        return $v;
    }

    public static function quote(string $v): string
    {
        if ($v === '' || preg_match('~^[A-Za-z0-9_./:@+,=-]+$~', $v)) {
            return $v;
        }
        if (! str_contains($v, "'") && ! str_contains($v, "\n")) {
            return "'".$v."'";
        }

        return '"'.strtr($v, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', '$' => '\\$']).'"';
    }
}
