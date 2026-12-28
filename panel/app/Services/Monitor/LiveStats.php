<?php

namespace App\Services\Monitor;

use App\Models\IpBlock;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Facades\Cache;

/**
 * 读取 agent 的实时数据（monitor.live）。
 */
class LiveStats
{
    /** 菜单中需要关注的事项数量的缓存键。 */
    public const ATTENTION_KEY = 'cpx.monitor.attention';

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 最近 $window 秒内的平均值；若提供 $history，还包含该站点的采样。
     *
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function snapshot(int $window, ?string $history = null): array
    {
        $params = ['window' => $window];
        if ($history !== null) {
            $params['history'] = $history;
        }

        return (array) $this->agent->call('monitor.live', $params, 5);
    }

    /**
     * 尚未被封禁的可疑地址。
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<array<string, mixed>>
     */
    public static function openSuspects(array $snapshot): array
    {
        $blocked = IpBlock::active()->pluck('address')->all();

        return array_values(array_filter($snapshot['suspects'] ?? [], function ($s) use ($blocked) {
            foreach ($blocked as $b) {
                if (IpBlocks::contains($b, $s['ip'])) {
                    return false;
                }
            }

            return ($s['count'] ?? 0) > 0;
        }));
    }

    /**
     * 存在问题的站点数量加上当前发起攻击的地址数量，作为菜单徽章记忆下来。
     *
     * @param  array<string, mixed>  $snapshot
     */
    public static function rememberAttention(array $snapshot): int
    {
        $open = self::openSuspects($snapshot);
        $attacked = array_count_values(array_filter(array_column($open, 'target')));
        // 同一站点上违反两条规则的同一地址只算一次攻击。
        $count = count(array_unique(array_map(fn ($s) => $s['ip'].'|'.$s['target'], $open)));
        foreach ($snapshot['sites'] ?? [] as $u) {
            [, $rank] = Health::site($u, 0, false);
            if ($rank <= 2 && ! isset($attacked[$u['domain']])) {
                $count++;
            }
        }
        Cache::put(self::ATTENTION_KEY, $count, now()->addMinutes(3));

        return $count;
    }
}
