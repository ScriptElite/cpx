<?php

namespace App\Services\Mail;

use App\Services\Dns\DnsSettings;
use Illuminate\Support\Facades\Cache;

/**
 * 服务器的反向 DNS（PTR）记录，按其他邮件服务器的检查方式来看。
 * Gmail、Outlook 以及大多数其他服务都会拒收来自 PTR 记录缺失、
 * 或 PTR 指向的主机未反向指向该 IP 的地址的邮件，因此本服务器
 * Postfix 发出的邮件会被退回，而面板却以为它已发出。该记录在
 * 托管公司处设置，而不是在此处。
 */
class ReverseDns
{
    /** 应答的复用秒数。 */
    public const CACHE_SECONDS = 600;

    public function __construct(private readonly DnsSettings $dns) {}

    /**
     * 本服务器 IPv4 地址发出的邮件可能被拒收的原因，或 PTR 记录
     * 正确、未知、关闭查询时为 null。
     */
    public function problem(): ?string
    {
        $ip = $this->dns->ipv4();
        if (! config('cpx.mail.check_dns') || $ip === null || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }
        [$name, $back] = Cache::remember('reverse-dns|'.$ip, self::CACHE_SECONDS, fn () => [$host = $this->ptr($ip), $host === null ? [] : $this->addresses($host)]);
        if ($name === null) {
            return __(':ip has no reverse DNS (PTR) record. Gmail and Outlook refuse mail sent from this server. Set it to the server\'s name in your hosting company\'s control panel, or enter an SMTP server.', ['ip' => $ip]);
        }
        if (! in_array($ip, $back, true)) {
            return __('The reverse DNS (PTR) record of :ip names :name, but the A record of that name is not :ip. Gmail and Outlook refuse mail sent from this server. Add an A record for :name pointing at :ip or fix the PTR record.', ['ip' => $ip, 'name' => $name]);
        }

        return null;
    }

    /**
     * 清除缓存的应答，供修复后的“再次检查”使用。
     */
    public function forget(): void
    {
        if ($ip = $this->dns->ipv4()) {
            Cache::forget('reverse-dns|'.$ip);
        }
    }

    /**
     * $ip 的 PTR 记录所指向的主机名，不含结尾的点。
     */
    protected function ptr(string $ip): ?string
    {
        $records = @dns_get_record(implode('.', array_reverse(explode('.', $ip))).'.in-addr.arpa', DNS_PTR);
        foreach ($records ?: [] as $r) {
            if (($r['type'] ?? '') === 'PTR' && ($r['target'] ?? '') !== '') {
                return rtrim(strtolower($r['target']), '.');
            }
        }

        return null;
    }

    /**
     * @return list<string> $host 所指向的 IPv4 地址
     */
    protected function addresses(string $host): array
    {
        return array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? null, @dns_get_record($host, DNS_A) ?: [])));
    }
}
