<?php

namespace App\Services\Mail;

use Illuminate\Support\Facades\Cache;

/**
 * 像其他邮件服务器那样通过公共 DNS 查询记录，以判断
 * 在此处写入的记录是否已传播到互联网。
 */
class PublicDns
{
    /** 应答的复用秒数。 */
    public const CACHE_SECONDS = 120;

    private const TYPES = ['A' => DNS_A, 'AAAA' => DNS_AAAA, 'CNAME' => DNS_CNAME, 'MX' => DNS_MX, 'TXT' => DNS_TXT, 'SRV' => DNS_SRV];

    /**
     * 面板记录形式中 $name 处 $type 的记录：MX 为 "10 mail.x."，
     * SRV 为优先级在前的 "1 465 host."，主机名带结尾的点。
     * 关闭查询时为 null。
     *
     * @return list<string>|null
     */
    public function lookup(string $name, string $type): ?array
    {
        if (! config('cpx.mail.check_dns')) {
            return null;
        }

        return Cache::remember($this->key($name, $type), self::CACHE_SECONDS, fn () => $this->query($name, $type));
    }

    /**
     * 清除缓存的应答，供“再次检查”按钮使用。
     *
     * @param  list<array{0: string, 1: string}>  $pairs  [name, type]
     */
    public function forget(array $pairs): void
    {
        foreach ($pairs as [$name, $type]) {
            Cache::forget($this->key($name, $type));
        }
    }

    /**
     * @return list<string>
     */
    protected function query(string $name, string $type): array
    {
        $records = @dns_get_record($name, self::TYPES[$type] ?? DNS_ANY);
        $out = [];
        foreach ($records ?: [] as $r) {
            if (($r['type'] ?? '') !== $type) {
                continue;
            }
            $out[] = match ($type) {
                'A' => $r['ip'],
                'AAAA' => inet_ntop((string) inet_pton($r['ipv6'])) ?: $r['ipv6'],
                'CNAME' => strtolower($r['target']).'.',
                'MX' => $r['pri'].' '.strtolower($r['target']).'.',
                'SRV' => $r['pri'].' '.$r['weight'].' '.$r['port'].' '.strtolower($r['target']).'.',
                'TXT' => implode('', $r['entries'] ?? [$r['txt']]),
            };
        }

        return $out;
    }

    private function key(string $name, string $type): string
    {
        return 'public-dns:'.$type.':'.$name;
    }
}
