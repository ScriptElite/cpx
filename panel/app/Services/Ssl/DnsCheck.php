<?php

namespace App\Services\Ssl;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Dns\DnsSettings;

/**
 * 检查主机名是否解析到本服务器，按照 Let's Encrypt 将看到的方式：
 * 通过公共 DNS 解析，而不是面板自身的区域。
 *
 * 位于 Cloudflare 代理之后的名称会解析到 Cloudflare，而绝不会解析到本服务器。
 * Cloudflare 会将 Let's Encrypt 的 HTTP 验证转发到源站（通过 HTTP，或通过
 * HTTPS 转发到默认服务器，后者同样会响应），因此此类名称算作指向这里；
 * 若其源站是另一台服务器，验证会失败，并像其他失败一样重试。
 */
class DnsCheck
{
    /**
     * Cloudflare 的代理地址（https://www.cloudflare.com/ips/）。
     */
    public const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** @var list<string>|null */
    private ?array $addresses = null;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly DnsSettings $settings,
    ) {}

    /**
     * @return array{ok: bool, found: list<string>, proxied: bool}
     */
    public function check(string $name): array
    {
        if (! config('cpx.ssl.check_dns')) {
            return ['ok' => true, 'found' => [], 'proxied' => false];
        }
        $found = $this->lookup($name);
        if (array_intersect($found, $this->serverAddresses()) !== []) {
            return ['ok' => true, 'found' => $found, 'proxied' => false];
        }
        $proxied = $found !== [] && array_filter($found, fn ($ip) => ! self::isCloudflare($ip)) === [];

        return ['ok' => $proxied, 'found' => $found, 'proxied' => $proxied];
    }

    /**
     * $ip 是否为 Cloudflare 的某个代理地址。
     */
    public static function isCloudflare(string $ip): bool
    {
        $addr = @inet_pton($ip);
        if ($addr === false) {
            return false;
        }
        foreach (self::CLOUDFLARE as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $base = (string) inet_pton($net);
            if (strlen($base) !== strlen($addr)) {
                continue;
            }
            $bytes = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            if (substr($addr, 0, $bytes) !== substr($base, 0, $bytes)) {
                continue;
            }
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($addr[$bytes]) & $mask) === (ord($base[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    /**
     * $name 的 A 和 AAAA 地址，会跟随 CNAME。
     *
     * @return list<string>
     */
    public function lookup(string $name): array
    {
        $records = @dns_get_record($name, DNS_A | DNS_AAAA);
        $out = [];
        foreach ($records ?: [] as $r) {
            $ip = $r['ip'] ?? $r['ipv6'] ?? null;
            if ($ip !== null && in_array($r['type'] ?? '', ['A', 'AAAA'], true)) {
                $out[] = inet_ntop(inet_pton($ip)) ?: $ip;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 本服务器响应的地址：DNS 设置中设置的地址（NAT 后的公网地址）
     * 以及 agent 看到的地址。
     *
     * @return list<string>
     */
    public function serverAddresses(): array
    {
        if ($this->addresses !== null) {
            return $this->addresses;
        }
        $list = array_filter([$this->settings->ipv4(), $this->settings->ipv6()]);
        try {
            $found = $this->agent->call('system.addresses');
            $list = [...$list, ...($found['ipv4'] ?? []), ...($found['ipv6'] ?? [])];
        } catch (AgentException) {
            // 只要设置项已填写，它们就足够了。
        }

        return $this->addresses = array_values(array_unique(array_map(
            fn ($ip) => inet_ntop((string) inet_pton($ip)) ?: $ip,
            array_filter($list, fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false),
        )));
    }
}
