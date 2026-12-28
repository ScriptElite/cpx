<?php

namespace App\Services\Security;

use App\Models\IpAllow;
use App\Models\IpBlock;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Monitor\IpBlocks;
use App\Services\Monitor\MonitorException;
use App\Services\Ssl\DnsCheck;
use App\Support\ReadOnlyGuard;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 放行地址：永不被封禁的地址和前缀。列表保存在 ip_allows 中；列表每次变化时
 * 都会把完整列表发送给 agent，并保存在防火墙（在任何封禁之前接受）、
 * Nginx（在任何拒绝之前放行）以及 Fail2ban 的 ignoreip 中。
 * 对某个地址的封禁在该地址转为放行后会被解除；其周围的更宽封禁保持存在，
 * 放行地址可从中通过。
 *
 * 服务器自身地址和 Cloudflare 的代理地址段始终放行，不在列表中。
 */
class IpAllows
{
    /** 列表可容纳的条目数（agent 单次调用的上限）。 */
    public const MAX = 1000;

    /** 服务器自身的地址，以 agent 最近一次报告的形式。 */
    private const OWN_CACHE = 'ip-allows.own';

    /** 在修改列表并同步给 agent 期间持有，避免两次修改交错执行。 */
    public const LOCK = 'ip-allows.push';

    public function __construct(
        private readonly AgentClient $agent,
        private readonly IpBlocks $blocks,
    ) {}

    /**
     * 放行一个地址或前缀。
     *
     * @return array{allow: IpAllow, lifted: list<int>} 该条目，以及被其解除的封禁 id
     *
     * @throws MonitorException 当无法放行时
     * @throws AgentException 当 agent 无法应用该列表时；此时不存储任何内容
     */
    public function add(string $address, string $note = '', ?User $by = null): array
    {
        $result = $this->addMany([['address' => $address, 'note' => $note]], $by);
        if ($result['allows'] === []) {
            throw new MonitorException($result['skipped'][0]['message']);
        }

        return ['allow' => IpAllow::findOrFail($result['allows'][0]), 'lifted' => $result['lifted']];
    }

    /**
     * 通过一次 agent 调用放行多个地址。无法放行的条目会被跳过，
     * 并附上一句原因说明。
     *
     * @param  list<array{address: string, note?: ?string}>  $entries
     * @return array{allows: list<int>, lifted: list<int>, skipped: list<array{text: string, message: string}>}
     *
     * @throws MonitorException 当列表将超过 MAX，或他人正在修改它时
     * @throws AgentException
     */
    public function addMany(array $entries, ?User $by = null): array
    {
        $known = IpAllow::all();
        $own = $this->own();
        $new = [];
        $skipped = [];
        foreach ($entries as $entry) {
            try {
                $address = $this->check((string) $entry['address'], $known, $own);
            } catch (MonitorException $e) {
                $skipped[] = ['text' => trim((string) $entry['address']), 'message' => $e->getMessage()];

                continue;
            }
            $known->push(new IpAllow(['address' => $address]));
            $new[$address] = mb_substr(trim((string) ($entry['note'] ?? '')), 0, 200);
        }
        if ($new === []) {
            return ['allows' => [], 'lifted' => [], 'skipped' => $skipped];
        }
        if ($known->count() > self::MAX) {
            throw new MonitorException(__('The allowed list holds at most :n addresses.', ['n' => number_format(self::MAX, 0, ',', '.')]));
        }
        // 仅当 agent 接受了该列表时才保留这些行。
        $ids = self::alone(fn () => DB::transaction(function () use ($new, $by) {
            $ids = [];
            foreach ($new as $address => $note) {
                $ids[] = IpAllow::create(['address' => $address, 'note' => $note !== '' ? $note : null, 'user_id' => $by?->id])->id;
            }
            $this->push();

            return $ids;
        }));

        // Fail2ban 可能刚刚封禁了其中之一；面板每分钟读取一次其封禁列表。
        try {
            app(Fail2ban::class)->sync();
        } catch (AgentException) {
            // 面板已经知道的封禁仍会被解除。
        }

        return ['allows' => $ids, 'lifted' => $this->blocks->unblockMany($this->blockedInside(array_keys($new)), $by, 'allowed'), 'skipped' => $skipped];
    }

    /**
     * 从列表中移除条目。按 addMany() 的接收格式返回它们，供撤销使用。
     *
     * @param  iterable<IpAllow>  $allows
     * @return list<array{address: string, note: ?string}>
     *
     * @throws AgentException 当 agent 无法应用该列表时；此时不移除任何内容
     * @throws MonitorException 当他人正在修改列表时
     */
    public function remove(iterable $allows): array
    {
        $allows = new Collection($allows);
        if ($allows->isEmpty()) {
            return [];
        }

        return self::alone(fn () => DB::transaction(function () use ($allows) {
            $removed = $allows->map(fn (IpAllow $a) => ['address' => $a->address, 'note' => $a->note])->values()->all();
            IpAllow::whereKey($allows->modelKeys())->delete();
            $this->push();

            return $removed;
        }));
    }

    /**
     * 放行 $address（地址或前缀）的条目；列表未完整覆盖它时为 null。
     */
    public function covering(string $address): ?IpAllow
    {
        return self::match($address, IpAllow::all());
    }

    /**
     * @param  iterable<IpAllow>  $allows
     */
    public static function match(string $address, iterable $allows): ?IpAllow
    {
        foreach ($allows as $allow) {
            // 前缀只会被至少同样宽的条目覆盖。
            if (IpBlocks::covers($allow->address, $address)) {
                return $allow;
            }
        }

        return null;
    }

    /**
     * 服务器自身的地址，始终放行。
     *
     * @return list<string>
     */
    public function own(): array
    {
        return self::serverAddresses($this->agent);
    }

    /**
     * 服务器自身的地址，最多每十分钟向 agent 查询一次；无法连接 agent 时
     * 返回空列表。当 agent 的放行地址列表与面板不一致时（例如在恢复之后，
     * 或迁移到另一台服务器后），会把面板的列表发给它。只读管理员不执行此操作，
     * 因其不修改任何内容；在他人正在修改列表时也不执行：他们发送的内容就是列表。
     *
     * @return list<string>
     */
    public static function serverAddresses(AgentClient $agent): array
    {
        $own = Cache::get(self::OWN_CACHE);
        if (is_array($own)) {
            return $own;
        }
        try {
            $answer = (array) $agent->call('firewall.allow.list', [], 15);
            $lock = ReadOnlyGuard::active() ? null : Cache::lock(self::LOCK, 120);
            if ($lock?->get()) {
                try {
                    $wanted = IpAllow::orderBy('id')->pluck('address')->all();
                    $held = array_map('strval', (array) ($answer['allowed'] ?? []));
                    if (array_diff($wanted, $held) !== [] || array_diff($held, $wanted) !== []) {
                        $answer = (array) $agent->call('firewall.allow.apply', ['addresses' => $wanted], config('cpx.agent.job_timeout'));
                    }
                } finally {
                    $lock->release();
                }
            }
        } catch (AgentException) {
            return [];
        }
        $own = array_values(array_map('strval', (array) ($answer['own'] ?? [])));
        Cache::put(self::OWN_CACHE, $own, now()->addMinutes(10));

        return $own;
    }

    /**
     * 在没有其他修改进行时执行对列表的一次修改。
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     *
     * @throws MonitorException 当另一项修改在半分钟后仍未完成时
     */
    private static function alone(Closure $change): mixed
    {
        try {
            return Cache::lock(self::LOCK, 120)->block(30, $change);
        } catch (LockTimeoutException) {
            throw new MonitorException(__('The allowed addresses are being changed by another action right now; try again in a moment.'));
        }
    }

    /**
     * 将当前列表发送给 agent。
     *
     * @throws AgentException
     */
    private function push(): void
    {
        $answer = (array) $this->agent->call('firewall.allow.apply', ['addresses' => IpAllow::orderBy('id')->pluck('address')->all()], config('cpx.agent.job_timeout'));
        if (isset($answer['own'])) {
            Cache::put(self::OWN_CACHE, array_values(array_map('strval', (array) $answer['own'])), now()->addMinutes(10));
        }
    }

    /**
     * @param  Collection<int, IpAllow>  $known
     * @param  list<string>  $own
     *
     * @throws MonitorException
     */
    private function check(string $address, Collection $known, array $own): string
    {
        $address = IpBlocks::normalize($address, allow: true);
        $base = explode('/', $address)[0];
        $cloudflare = DnsCheck::isCloudflare($base);
        foreach (DnsCheck::CLOUDFLARE as $cidr) {
            $cloudflare = $cloudflare || IpBlocks::contains($address, explode('/', $cidr)[0]);
        }
        if ($cloudflare) {
            throw new MonitorException(__(':address is one of Cloudflare\'s proxy addresses; those are always allowed.', ['address' => $address]));
        }
        if (in_array($address, $own, true)) {
            throw new MonitorException(__(':address is the server\'s own address; it is always allowed.', ['address' => $address]));
        }
        $entry = self::match($address, $known);
        if ($entry !== null) {
            throw new MonitorException($entry->address === $address
                ? __(':address is already allowed.', ['address' => $address])
                : __(':address is already allowed (:entry).', ['address' => $address, 'entry' => $entry->address]));
        }

        return $address;
    }

    /**
     * 给定放行条目内部地址上当前生效的封禁。
     *
     * @param  list<string>  $allowed
     * @return Collection<int, IpBlock>
     */
    private function blockedInside(array $allowed): Collection
    {
        $ranges = array_values(array_filter($allowed, fn (string $a) => str_contains($a, '/')));
        $blocks = IpBlock::active()->whereIn('address', $allowed)->get();
        if ($ranges === []) {
            return $blocks;
        }
        $entries = array_map(fn (string $a) => new IpAllow(['address' => $a]), $ranges);

        return $blocks->concat(IpBlock::active()->whereNotIn('address', $allowed)->get()->filter(fn (IpBlock $b) => self::match($b->address, $entries) !== null));
    }
}
