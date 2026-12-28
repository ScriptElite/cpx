<?php

namespace App\Services\Dns;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;

/**
 * 辅助名称服务器：PowerDNS 允许其传送每个区域并获知每次更改的
 * 地址。agent 维护该列表（Services 页面也会显示它），并据此切换
 * 区域及其目录。
 */
class Secondaries
{
    /** 允许传送区域的地址数量上限（agent 的限制）。 */
    public const MAX = 32;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * agent 所报告的辅助服务器，DNS 服务器无法应答时为 null。
     *
     * @return array{addresses: list<string>, notify: list<string>, catalog: string, zones: int}|null
     */
    public function get(): ?array
    {
        try {
            $res = (array) $this->agent->call('dns.secondaries.get');
        } catch (AgentException) {
            return null;
        }

        return self::shape($res);
    }

    /**
     * 允许这些地址；PowerDNS 会为此重启。返回新的状态，
     * 或失败原因。
     *
     * @param  list<string>  $addresses
     * @return array{addresses: list<string>, notify: list<string>, catalog: string, zones: int}|string
     */
    public function set(array $addresses): array|string
    {
        try {
            $res = (array) $this->agent->call('dns.secondaries.set', ['addresses' => array_values($addresses)], 120);
        } catch (AgentUnavailableException) {
            return __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".');
        } catch (AgentException $e) {
            return $e->reason;
        }

        return self::shape($res);
    }

    /**
     * 输入到一个字段中的地址：每行一个（逗号和空格也可以），
     * 空行会略去。
     *
     * @return list<string>
     */
    public static function lines(string $text): array
    {
        return array_values(array_filter(preg_split('/[\s,]+/', trim($text)) ?: [], fn ($v) => $v !== ''));
    }

    /** 一个 IPv4 或 IPv6 地址，或 CIDR 形式的网络。 */
    public static function isAddress(string $value): bool
    {
        [$ip, $bits] = array_pad(explode('/', $value, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($bits === null) {
            return true;
        }
        $max = str_contains($ip, ':') ? 128 : 32;

        return ctype_digit($bits) && (int) $bits <= $max;
    }

    /**
     * @param  array<string, mixed>  $res
     * @return array{addresses: list<string>, notify: list<string>, catalog: string, zones: int}
     */
    private static function shape(array $res): array
    {
        return [
            'addresses' => array_values((array) ($res['addresses'] ?? [])),
            'notify' => array_values((array) ($res['notify'] ?? [])),
            'catalog' => (string) ($res['catalog'] ?? ''),
            'zones' => (int) ($res['zones'] ?? 0),
        ];
    }
}
