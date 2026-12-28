<?php

namespace App\Services\Cloudflare;

use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Ssl\DnsCheck;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Cloudflare 代理所用的连接地址，按其官方发布的内容获取。agent 信任
 * 这些地址以获取访客的真实地址（Nginx 的 real_ip），并拒绝
 * 封禁它们。
 */
class CloudflareRanges
{
    public const SOURCES = ['https://www.cloudflare.com/ips-v4', 'https://www.cloudflare.com/ips-v6'];

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 获取列表并交给 agent。无法读取的列表会保留当前生效的那份。
     * 返回发送的网段数量。
     *
     * @throws AgentException
     */
    public function update(): int
    {
        $ranges = $this->fetch();
        $this->agent->call('web.edge.apply', ['ranges' => $ranges ?? []]);
        if ($ranges !== null) {
            Setting::put('cloudflare.ips_updated_at', now()->toIso8601String());
        }

        return count($ranges ?? DnsCheck::CLOUDFLARE);
    }

    /**
     * Cloudflare 当前的网段；无法读取或看起来不正确（仅限于少量
     * IPv4 与 IPv6 网段）时返回 null。
     *
     * @return list<string>|null
     */
    public function fetch(): ?array
    {
        $out = [];
        foreach (self::SOURCES as $url) {
            try {
                $res = Http::timeout(15)->connectTimeout(8)->get($url);
            } catch (Throwable) {
                return null;
            }
            if (! $res->successful()) {
                return null;
            }
            $found = 0;
            foreach (preg_split('/\s+/', trim($res->body())) ?: [] as $line) {
                if ($line !== '' && self::isRange($line)) {
                    $out[] = $line;
                    $found++;
                }
            }
            if ($found === 0) {
                return null;
            }
        }

        return count($out) >= 4 && count($out) <= 200 ? array_values(array_unique($out)) : null;
    }

    private static function isRange(string $cidr): bool
    {
        if (! preg_match('#^([0-9a-f.:]+)/(\d{1,3})$#i', $cidr, $m) || filter_var($m[1], FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $v6 = str_contains($m[1], ':');

        return (int) $m[2] >= ($v6 ? 16 : 8) && (int) $m[2] <= ($v6 ? 128 : 32);
    }
}
