<?php

namespace App\Services\Dns;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\DnsRecords;

/**
 * 根据服务器范围的设置构建新区域的初始记录。
 */
class ZoneTemplate
{
    public function __construct(
        private readonly DnsSettings $settings,
        private readonly AgentClient $agent,
    ) {}

    /**
     * 新区域所使用的名称服务器。
     *
     * @return list<string> 完整名称，带结尾的点
     */
    public function nameservers(string $zone): array
    {
        $ns = $this->settings->nameservers() ?: ['ns1.'.$zone, 'ns2.'.$zone];

        return array_map(fn ($h) => rtrim($h, '.').'.', $ns);
    }

    /**
     * $zone 的初始记录：NS 记录、区域内名称服务器的地址记录
     * （ns1.<zone>，若其有自己的地址则用该地址），然后是模板行。
     *
     * @param  bool  $onlyNameservers  用于空区域（仅 NS 与 SOA）
     * @return list<array{name: string, type: string, content: string, priority: ?int, ttl: int}>
     */
    public function records(string $zone, bool $onlyNameservers = false): array
    {
        $this->detectAddresses();
        $ttl = $this->settings->defaultTtl();
        $ip = ['<ip4>' => $this->settings->ipv4(), '<ip6>' => $this->settings->ipv6()];

        $records = [];
        $add = function (string $name, string $type, string $content, ?int $priority = null, ?int $rowTtl = null) use (&$records, $ttl) {
            foreach ($records as $r) {
                if ($r['name'] === $name && $r['type'] === $type && $r['content'] === $content) {
                    return;
                }
            }
            $records[] = ['name' => $name, 'type' => $type, 'content' => $content, 'priority' => $priority, 'ttl' => $rowTtl ?? $ttl];
        };

        $nameservers = $this->nameservers($zone);
        foreach ($nameservers as $ns) {
            $add('@', 'NS', $ns);
        }
        $own = $this->settings->nameserverIps();
        foreach ($nameservers as $ns) {
            if (str_ends_with($ns, '.'.$zone.'.')) {
                $label = substr($ns, 0, -strlen('.'.$zone.'.'));
                // 拥有自己地址的名称服务器只得到该 A 记录；
                // 本服务器的 IPv6 地址可能并非它的。
                if (($ip4 = $own[rtrim($ns, '.')] ?? null) !== null && $ip4 !== $ip['<ip4>']) {
                    $add($label, 'A', $ip4);

                    continue;
                }
                foreach (['A' => '<ip4>', 'AAAA' => '<ip6>'] as $type => $placeholder) {
                    if ($ip[$placeholder]) {
                        $add($label, $type, $ip[$placeholder]);
                    }
                }
            }
        }
        if ($onlyNameservers) {
            return $records;
        }

        foreach ($this->settings->template() as $row) {
            $content = str_replace('<domain>', $zone, $row['content']);
            if (str_contains($content, '<ip4>') || str_contains($content, '<ip6>')) {
                $value = $ip[trim($content)] ?? null;
                if ($value === null) {
                    continue;
                }
                $content = $value;
            }
            [$content, $error] = DnsRecords::normalizeContent($row['type'], $content, $zone);
            $name = DnsRecords::normalizeName(str_replace('<domain>', $zone, $row['name']), $zone);
            if ($error !== null || $name === null) {
                continue;
            }
            // CNAME 不能与其他记录同名。
            if ($row['type'] === 'CNAME' && collect($records)->contains('name', $name)) {
                continue;
            }
            $add($name, $row['type'], $content, $row['priority'] ?? null, $row['ttl'] ?? null);
        }

        return $records;
    }

    /**
     * 首次构建区域时向 agent 询问服务器的公网地址，
     * 使 A 和 AAAA 记录无需访问设置页面即可工作。
     */
    public function detectAddresses(): void
    {
        if ($this->settings->hasAddresses()) {
            return;
        }
        try {
            $found = $this->agent->call('system.addresses');
        } catch (AgentException) {
            return;
        }
        $this->settings->save([
            'ipv4' => $found['ipv4'][0] ?? null,
            'ipv6' => $found['ipv6'][0] ?? null,
        ]);
    }
}
