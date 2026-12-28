<?php

namespace App\Support;

/**
 * 数据库用户可连接的主机，按 agent 接受的形式书写：% （任意地址）、
 * IPv4 或 IPv6 地址、形如 88.247.120.0/28 的 IPv4 网段，
 * 或形如 10.8.0.% 的 IPv4 前缀。
 */
final class DatabaseHosts
{
    public const ANY = '%';

    /** 每个用户最多允许的主机数。 */
    public const MAX = 20;

    /**
     * 从自由文本中解析主机：每行一个，或以逗号、空格分隔。
     *
     * @return list<string>
     */
    public static function parse(string $text): array
    {
        $hosts = preg_split('/[\s,;]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique($hosts));
    }

    public static function valid(string $host): bool
    {
        if ($host === self::ANY) {
            return true;
        }
        if (str_ends_with($host, '.%')) {
            $parts = explode('.', substr($host, 0, -2));
            if (count($parts) > 3) {
                return false;
            }
            foreach ($parts as $part) {
                if (! preg_match('/^(0|[1-9][0-9]{0,2})$/', $part) || (int) $part > 255) {
                    return false;
                }
            }

            return true;
        }
        if (str_contains($host, '/')) {
            [$address, $bits] = explode('/', $host, 2);
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ! preg_match('/^(0|[1-9][0-9]?)$/', $bits) || (int) $bits > 32) {
                return false;
            }
            // 该地址必须是网络的第一个地址。
            $mask = (int) $bits === 0 ? 0 : (~0 << (32 - (int) $bits)) & 0xFFFFFFFF;

            return (ip2long($address) & $mask) === ip2long($address);
        }

        return filter_var($host, FILTER_VALIDATE_IP) !== false && ! str_contains($host, '%');
    }
}
