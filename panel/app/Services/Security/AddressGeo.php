<?php

namespace App\Services\Security;

use App\Models\IpAllow;
use App\Models\IpBlock;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Stats\SiteStats;
use App\Support\ReadOnlyGuard;
use Illuminate\Support\Facades\Cache;

/**
 * 被封禁和放行地址所属的国家，取自 agent 的国家表（记录地址注册所在地，
 * 与站点统计使用同一张表）。每行只在其首次展示时查询一次，
 * 之后保留其国家。
 */
class AddressGeo
{
    /** 表中未知的地址：私有、保留或过新。 */
    public const UNKNOWN = 'ZZ';

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 为尚无国家的行设置国家。当 agent 没有国家表或无法连接时不存储任何内容，
     * 这些行会在下次再次查询。
     *
     * @param  iterable<IpBlock|IpAllow>  $rows
     */
    public function fill(iterable $rows): void
    {
        $missing = [];
        foreach ($rows as $row) {
            if ($row->country === null) {
                $missing[] = $row;
            }
        }
        if ($missing === []) {
            return;
        }
        try {
            $answer = (array) $this->agent->call('geo.lookup', ['addresses' => array_values(array_unique(array_map(fn ($r) => $r->address, $missing)))], 15);
        } catch (AgentException) {
            return;
        }
        if (! ($answer['loaded'] ?? false)) {
            return;
        }
        foreach ($missing as $row) {
            $code = strtoupper((string) ($answer['countries'][$row->address] ?? ''));
            $row->country = preg_match('/^[A-Z]{2}$/', $code) === 1 ? $code : self::UNKNOWN;
            // 获知国家并不算对封禁的修改：其时间保持不变，只读管理员的页面也像其他人一样保存它。
            $row->timestamps = false;
            ReadOnlyGuard::bookkeeping(fn () => $row->save());
            $row->timestamps = true;
        }
    }

    /**
     * 非行记录地址（例如服务器自身地址）所属的国家：地址 => 代码，
     * 不含表中未知的地址。每天向 agent 查询一次。
     *
     * @param  list<string>  $addresses
     * @return array<string, string>
     */
    public function lookup(array $addresses): array
    {
        if ($addresses === []) {
            return [];
        }
        $key = 'address-geo:'.md5(implode(',', $addresses));
        $known = Cache::get($key);
        if (is_array($known)) {
            return $known;
        }
        try {
            $answer = (array) $this->agent->call('geo.lookup', ['addresses' => array_values($addresses)], 15);
        } catch (AgentException) {
            return [];
        }
        if (! ($answer['loaded'] ?? false)) {
            return [];
        }
        $known = [];
        foreach ($addresses as $address) {
            $code = strtoupper((string) ($answer['countries'][$address] ?? ''));
            if (preg_match('/^[A-Z]{2}$/', $code) === 1) {
                $known[$address] = $code;
            }
        }
        Cache::put($key, $known, now()->addDay());

        return $known;
    }

    /**
     * 将 RU 转换成 "Russia" 等读者语言中的国家名；国家未知时返回 ''。
     */
    public static function name(?string $code): string
    {
        return $code === null || $code === self::UNKNOWN ? '' : SiteStats::country($code);
    }
}
