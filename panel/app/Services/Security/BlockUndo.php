<?php

namespace App\Services\Security;

use App\Models\IpAllow;
use App\Models\IpBlock;
use App\Models\User;
use App\Services\Agent\AgentException;
use App\Services\Monitor\IpBlocks;
use App\Services\Monitor\MonitorException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * IP 封禁页面的“撤销”功能。某个操作所做的改动会以令牌形式保留十分钟，
 * 只有执行该操作的人能使用该令牌，且只能使用一次。
 * 单个操作的各个步骤，按撤销顺序排列：
 *
 *  - unallow: 该操作新增的放行条目的 id；它们会被移除
 *  - forget:  该操作创建的封禁条目的 id；它们会被解除并删除对应行，
 *             因此撤销后的封禁不会留下历史记录
 *  - restore: 该操作修改过的封禁，以 IpBlocks 返回的形式
 *  - reblock: 该操作结束的封禁 id；它们会被重新启用
 *  - allow:   该操作从放行列表移除的条目
 *  - uncountry: 该操作封禁的国家代码；其封禁会被解除
 *  - country: 该操作解除的已封禁国家，以 CountryBlocks 返回的形式；
 *             它们会被恢复
 *  - scope:   操作之前国家封禁的作用范围
 *
 * @phpstan-import-type Snapshot from IpBlocks
 *
 * @phpstan-type Steps array{unallow?: list<int>, forget?: list<int>, restore?: array<int, Snapshot>, reblock?: list<int>, allow?: list<array{address: string, note?: ?string}>, uncountry?: list<string>, country?: list<array{code: string, user_id?: ?int, at?: ?string}>, scope?: ?string}
 */
class BlockUndo
{
    private const MINUTES = 10;

    public function __construct(
        private readonly IpBlocks $blocks,
        private readonly IpAllows $allows,
        private readonly CountryBlocks $countries,
    ) {}

    /**
     * 记录需要撤销的内容。返回用于提示消息的令牌。
     *
     * @param  Steps  $steps
     */
    public function keep(array $steps, User $by): string
    {
        $token = Str::random(32);
        Cache::put(self::key($token, $by), array_filter($steps), now()->addMinutes(self::MINUTES));

        return $token;
    }

    /**
     * 撤销 $token 背后的操作。无可撤销内容时返回 false：
     * 令牌未知、已使用、已过期或属于他人。
     *
     * @throws AgentException
     * @throws MonitorException
     */
    public function run(string $token, User $by): bool
    {
        /** @var Steps|null $steps */
        $steps = Cache::pull(self::key($token, $by));
        if (! is_array($steps)) {
            return false;
        }
        if (! empty($steps['unallow'])) {
            $this->allows->remove(IpAllow::whereKey($steps['unallow'])->get());
        }
        if (! empty($steps['forget'])) {
            $created = IpBlock::whereKey($steps['forget'])->get();
            $this->blocks->unblockMany($created, $by);
            IpBlock::whereKey($created->modelKeys())->delete();
        }
        if (! empty($steps['restore'])) {
            $this->blocks->restore($steps['restore']);
        }
        if (! empty($steps['reblock'])) {
            $this->blocks->reblockMany(IpBlock::whereKey($steps['reblock'])->get());
        }
        if (! empty($steps['allow'])) {
            $this->allows->addMany($steps['allow'], $by);
        }
        if (! empty($steps['uncountry'])) {
            $this->countries->unblock($steps['uncountry']);
        }
        if (! empty($steps['country']) || ! empty($steps['scope'])) {
            $this->countries->restore($steps['country'] ?? [], $steps['scope'] ?? null);
        }

        return true;
    }

    private static function key(string $token, User $by): string
    {
        return 'ip-blocks.undo:'.$by->id.':'.hash('sha256', $token);
    }
}
