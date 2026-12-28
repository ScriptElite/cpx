<?php

namespace App\Services\Dns;

use App\Models\Setting;

/**
 * 服务器范围的 DNS 设置：名称服务器、服务器地址、SOA
 * 默认值以及新区域的记录模板。
 */
class DnsSettings
{
    public const DEFAULT_SOA = ['refresh' => 10800, 'retry' => 3600, 'expire' => 604800, 'minimum' => 3600];

    /**
     * 每个新区域除 NS 记录（来自名称服务器设置）之外都会包含的记录。
     * <domain>、<ip4> 和 <ip6> 按区域替换；占位符没有值的行会被跳过。
     * 邮件记录（MX、SPF、DKIM、DMARC）不是模板行：它们会在为该域名
     * 开启邮件时写入（App\Services\Mail\MailDns）。
     */
    public const DEFAULT_TEMPLATE = [
        ['name' => '@', 'type' => 'A', 'content' => '<ip4>', 'priority' => null, 'ttl' => null],
        ['name' => '@', 'type' => 'AAAA', 'content' => '<ip6>', 'priority' => null, 'ttl' => null],
        ['name' => 'www', 'type' => 'CNAME', 'content' => '<domain>.', 'priority' => null, 'ttl' => null],
    ];

    /**
     * 新区域所用的名称服务器。为空表示每个区域使用各自的
     * ns1.<zone> 和 ns2.<zone>，指向本服务器。
     *
     * @return list<string>
     */
    public function nameservers(): array
    {
        return array_values(Setting::get('dns.nameservers', []));
    }

    /**
     * 应答于本服务器之外的 IPv4 地址的名称服务器，按名称索引：
     * 例如第二台服务器，或本服务器的第二个地址。其余的
     * 指向 ipv4()。
     *
     * @return array<string, string>
     */
    public function nameserverIps(): array
    {
        $ips = Setting::get('dns.nameserver_ips');
        $ns2 = $this->nameservers()[1] ?? null;
        if ($ips === null && $ns2 !== null && ($ip = Setting::get('setup.ns2_ip'))) {
            // 由 0.1.6 之前的安装向导保存。
            return [$ns2 => $ip];
        }

        return (array) $ips;
    }

    /**
     * 名称服务器的 A 记录所显示的 IPv4 地址。
     */
    public function nameserverIp(string $host): ?string
    {
        return $this->nameserverIps()[rtrim(mb_strtolower($host), '.')] ?? $this->ipv4();
    }

    public function ipv4(): ?string
    {
        return Setting::get('dns.ipv4');
    }

    public function ipv6(): ?string
    {
        return Setting::get('dns.ipv6');
    }

    public function defaultTtl(): int
    {
        return (int) Setting::get('dns.default_ttl', 3600);
    }

    /**
     * 新区域的 SOA 邮箱；null 表示 hostmaster@<zone>。
     */
    public function hostmaster(): ?string
    {
        return Setting::get('dns.hostmaster') ?: null;
    }

    /**
     * @return array{refresh: int, retry: int, expire: int, minimum: int}
     */
    public function soa(): array
    {
        return array_merge(self::DEFAULT_SOA, Setting::get('dns.soa', []));
    }

    /**
     * @return list<array{name: string, type: string, content: string, priority: ?int, ttl: ?int}>
     */
    public function template(): array
    {
        return array_values(Setting::get('dns.template', self::DEFAULT_TEMPLATE));
    }

    /**
     * 管理员保存过设置页面，或地址已被检测到时，为 true。
     */
    public function hasAddresses(): bool
    {
        return $this->ipv4() !== null || $this->ipv6() !== null;
    }

    /**
     * @param  array{nameservers?: list<string>, nameserver_ips?: array<string, string>, ipv4?: ?string, ipv6?: ?string, default_ttl?: int, hostmaster?: ?string, soa?: array<string, int>, template?: list<array<string, mixed>>}  $values
     */
    public function save(array $values): void
    {
        foreach ($values as $key => $value) {
            Setting::put('dns.'.$key, $value);
        }
    }
}
