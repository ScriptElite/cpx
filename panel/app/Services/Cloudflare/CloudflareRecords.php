<?php

namespace App\Services\Cloudflare;

use App\Models\DnsRecord;
use App\Support\DnsRecords;

/**
 * 在面板的形式（相对名称、带结尾点的绝对主机名、单独存放的优先级）
 * 与 Cloudflare 的形式（完整名称、无结尾点、SRV 和 CAA 放入
 * data 对象）之间转换记录。
 */
class CloudflareRecords
{
    /** Cloudflare 的 "automatic" TTL；经代理的记录始终使用它。 */
    public const AUTO_TTL = 1;

    /**
     * 面板形式的 Cloudflare 记录；对于面板不保留的类型（HTTPS、
     * SVCB 等），返回 null，这类记录在面板中保持不变。
     *
     * @param  array<string, mixed>  $cf
     * @return array{name: string, type: string, content: string, priority: ?int, ttl: int, proxied: ?bool}|null
     */
    public static function fromCloudflare(array $cf, string $zone, int $defaultTtl): ?array
    {
        $type = strtoupper((string) ($cf['type'] ?? ''));
        if (! in_array($type, DnsRecords::TYPES, true)) {
            return null;
        }
        $name = DnsRecords::normalizeName((string) ($cf['name'] ?? ''), $zone);
        if ($name === null || ($type === 'NS' && $name === '@')) {
            return null;
        }
        $data = is_array($cf['data'] ?? null) ? $cf['data'] : [];
        $content = trim((string) ($cf['content'] ?? ''));
        $priority = null;
        switch ($type) {
            case 'CNAME':
            case 'NS':
            case 'MX':
                $content = $content === '.' ? '.' : rtrim(mb_strtolower($content), '.').'.';
                if ($type === 'MX') {
                    $priority = (int) ($cf['priority'] ?? 0);
                }
                break;
            case 'AAAA':
                $packed = @inet_pton($content);
                $content = $packed !== false ? (string) inet_ntop($packed) : $content;
                break;
            case 'TXT':
                $content = self::unquote($content);
                break;
            case 'SRV':
                if ($data !== []) {
                    $priority = (int) ($data['priority'] ?? 0);
                    $target = (string) ($data['target'] ?? '.');
                    $content = (int) ($data['weight'] ?? 0).' '.(int) ($data['port'] ?? 0).' '.($target === '.' ? '.' : rtrim(mb_strtolower($target), '.').'.');
                } else {
                    $priority = (int) ($cf['priority'] ?? 0);
                    $parts = preg_split('/\s+/', $content) ?: [];
                    if (count($parts) === 4) {
                        // "priority weight port target"
                        $priority = (int) array_shift($parts);
                    }
                    if (count($parts) !== 3) {
                        return null;
                    }
                    $content = (int) $parts[0].' '.(int) $parts[1].' '.($parts[2] === '.' ? '.' : rtrim(mb_strtolower($parts[2]), '.').'.');
                }
                break;
            case 'CAA':
                if ($data !== []) {
                    $content = (int) ($data['flags'] ?? 0).' '.strtolower((string) ($data['tag'] ?? 'issue')).' "'.trim((string) ($data['value'] ?? ''), '"').'"';
                }
                break;
        }
        $ttl = (int) ($cf['ttl'] ?? self::AUTO_TTL);

        return [
            'name' => $name,
            'type' => $type,
            'content' => $content,
            'priority' => $priority,
            'ttl' => $ttl === self::AUTO_TTL ? $defaultTtl : max(DnsRecords::MIN_TTL, min(DnsRecords::MAX_TTL, $ttl)),
            'proxied' => in_array($type, DnsRecord::PROXIABLE, true) ? (bool) ($cf['proxied'] ?? false) : null,
        ];
    }

    /**
     * Cloudflare 接受的面板记录的请求体。
     *
     * @return array<string, mixed>
     */
    public static function toCloudflare(DnsRecord $r, string $zone): array
    {
        $proxied = $r->canBeProxied() && (bool) $r->proxied;
        $body = [
            'type' => $r->type,
            'name' => DnsRecords::fqdn($r->name, $zone),
            'ttl' => $proxied ? self::AUTO_TTL : $r->ttl,
        ];
        if ($r->canBeProxied()) {
            $body['proxied'] = $proxied;
        }
        switch ($r->type) {
            case 'CNAME':
            case 'NS':
            case 'MX':
                $body['content'] = $r->content === '.' ? '.' : rtrim($r->content, '.');
                if ($r->type === 'MX') {
                    $body['priority'] = $r->priority ?? 0;
                }
                break;
            case 'SRV':
                [$weight, $port, $target] = array_pad(preg_split('/\s+/', $r->content) ?: [], 3, '.');
                $body['data'] = [
                    'priority' => $r->priority ?? 0,
                    'weight' => (int) $weight,
                    'port' => (int) $port,
                    'target' => $target === '.' ? '.' : rtrim($target, '.'),
                ];
                break;
            case 'CAA':
                if (preg_match('/^(\d+)\s+(\S+)\s+"?(.*?)"?$/', $r->content, $m)) {
                    $body['data'] = ['flags' => (int) $m[1], 'tag' => $m[2], 'value' => $m[3]];
                } else {
                    $body['content'] = $r->content;
                }
                break;
            default:
                $body['content'] = $r->content;
        }

        return $body;
    }

    /**
     * 用来判定两条记录相同的依据，无论它们位于哪一侧。
     *
     * @param  array{name: string, type: string, content: string, priority: ?int}|DnsRecord  $r
     */
    public static function identity(array|DnsRecord $r): string
    {
        $r = $r instanceof DnsRecord ? $r->toRecord() : $r;
        $content = in_array($r['type'], ['CNAME', 'NS', 'MX', 'SRV'], true) ? mb_strtolower($r['content']) : $r['content'];

        return $r['name'].'|'.$r['type'].'|'.$content.'|'.($r['priority'] ?? '');
    }

    /**
     * Cpx 所写入内容的指纹，用于日后判断面板中的副本自上次同步以来
     * 是否发生变化。
     */
    public static function hash(DnsRecord $r): string
    {
        return sha1(json_encode([$r->name, $r->type, $r->content, $r->priority, $r->ttl, $r->canBeProxied() ? (bool) $r->proxied : null]));
    }

    /**
     * 去掉 Cloudflare 可能为其加上的引号后的 TXT 内容："a" "b"
     * 表示单个值 ab。
     */
    public static function unquote(string $content): string
    {
        if (! str_starts_with($content, '"') || ! str_ends_with($content, '"') || strlen($content) < 2) {
            return $content;
        }
        if (! preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"\s*/', $content, $m, PREG_SET_ORDER)) {
            return $content;
        }
        $joined = implode('', array_map(fn ($x) => $x[0], $m));
        if (trim($joined) !== trim($content)) {
            return $content;
        }

        return (string) preg_replace('/\\\\(.)/s', '$1', implode('', array_map(fn ($x) => $x[1], $m)));
    }
}
