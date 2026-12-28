<?php

namespace App\Services\Security;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Facades\Cache;

/**
 * 某个地址在各站点上的活动：agent 会读取每个站点的访问日志，
 * 在繁忙服务器上可能耗时数秒，因此结果会保留五分钟。
 */
class AddressVisits
{
    /** 查询的最新请求数量。 */
    public const RECENT = 200;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * logs.address：按站点统计的请求、被拒绝的请求和登录尝试总数，
     * 以及最新请求。
     *
     * @param  bool  $fresh  即使已有缓存结果也向 agent 重新查询
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function for(string $address, bool $fresh = false): array
    {
        $key = 'ip-visits:'.$address;
        if ($fresh) {
            Cache::forget($key);
        }

        // agent 读取 20 秒后停止，并明确告知。
        return Cache::remember($key, now()->addMinutes(5), fn () => (array) $this->agent->call('logs.address', ['address' => $address, 'limit' => self::RECENT], 40));
    }
}
