<?php

namespace App\Services\Monitor;

use App\Models\IpAllow;
use App\Models\IpBlock;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Security\AddressList;
use App\Services\Security\AddressRanges;
use App\Services\Security\IpAllows;
use App\Services\Ssl\DnsCheck;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 在整个服务器上封禁地址（通过 agent 使用 nftables）。
 *
 * 这是 Cpx AI 无需询问即可执行的两种操作之一，因此所有调用都必须经过
 * 这里：来自实时监控或 IP 封禁页面的用户、API，或 source 为 "ai" 的
 * AI（其封禁必须在一日内结束）。
 *
 * 单个地址通过 block() 处理；列表通过 "many" 系列方法处理，这些方法每次
 * 调用最多向 agent 提交 MAX_BATCH 个地址，使防火墙和 Nginx 只变更一次，
 * 而不是每个地址变更一次。Fail2ban 的封禁也是同一张表中的行，但实际由
 * Fail2ban 管理：通过它解除和恢复；若给某个封禁设置新的时长，它会变成
 * 整个服务器级别的封禁。
 *
 * @phpstan-type Snapshot array{expires_at: ?string, reason: ?string, source: string, user_id: ?int, kind: ?string, site_id: ?int}
 * @phpstan-type Item array{address: string, minutes: ?int, reason: string, site_id: ?int, kind: ?string, keep: bool}
 * @phpstan-type Outcome array{blocks: Collection<int, IpBlock>, created: list<int>, previous: array<int, Snapshot>, replaced: list<int>, skipped: list<array{text: string, message: string}>}
 */
class IpBlocks
{
    /** Cpx AI 可自行设置的最长封禁时限。 */
    public const AI_MAX_MINUTES = 24 * 60;

    /** agent 单次调用接收的地址数量，也是单次粘贴列表可包含的上限。 */
    public const MAX_BATCH = 1000;

    /** 面板中提供的时长选项，单位为分钟；null 表示直到手动解除。 */
    public const DURATIONS = [60 => '1 hour', 1440 => '24 hours', 10080 => '7 days', 43200 => '30 days', 0 => 'Permanent'];

    /** Cloudflare 的代理网段，只读取一次。 */
    private static ?AddressRanges $cloudflare = null;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 封禁某个地址或前缀，或修改其已有的封禁。
     *
     * @param  int|null  $minutes  null 或 0：直到手动解除
     * @param  list<string>  $protect  必须保持可访问的地址，例如调用者自己的地址
     *
     * @throws MonitorException 无法封禁该地址时
     * @throws AgentException
     */
    public function block(string $address, ?int $minutes, string $reason = '', ?Site $site = null, ?string $kind = null,
        ?User $by = null, string $source = 'panel', array $protect = []): IpBlock
    {
        $address = self::normalize($address);
        $minutes = self::length($minutes, $source);
        $problem = $this->problem($address, $protect, AddressRanges::of(IpAllow::pluck('address')), []);
        if ($problem !== null) {
            throw new MonitorException(match ($problem[0]) {
                // 经代理的站点其所有访客都来自 Cloudflare 的地址。
                'cloudflare' => __(':address is one of Cloudflare\'s proxy addresses; blocking it would block every visitor coming through Cloudflare. Block the visitor\'s real address instead.', ['address' => $address]),
                'mine' => __(':address is the address of your own connection; if you block it you cannot reach the panel.', ['address' => $address]),
                default => __(':address is on the allowed list (:entry); remove it from there before blocking it.', ['address' => $address, 'entry' => $problem[1]]),
            });
        }

        try {
            $result = $this->agent->call('firewall.block', [
                'address' => $address,
                'seconds' => ($minutes ?? 0) * 60,
                'reason' => self::agentText($reason),
            ], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            if ($e->getCode() === -32602) {
                throw new MonitorException(self::agentMessage($e->getMessage()), previous: $e);
            }
            throw $e;
        }

        $data = [
            'address' => (string) ($result['address'] ?? $address),
            'reason' => $reason !== '' ? mb_substr($reason, 0, 200) : null,
            'site_id' => $site?->id,
            'kind' => $kind,
            'source' => $source,
            'user_id' => $by?->id,
            'expires_at' => $minutes ? now()->addMinutes($minutes) : null,
        ];
        // 同一地址的 Fail2ban 封禁是单独一行，且会保留。
        $existing = IpBlock::active()->where('source', '!=', 'fail2ban')->where('address', $data['address'])->latest('id')->first();
        if ($existing !== null) {
            $existing->update($data);

            return $existing;
        }

        return IpBlock::create($data);
    }

    /**
     * 立即解除封禁。
     *
     * @param  string  $ended  结束方式，供历史记录使用（参见 ip_blocks 迁移）
     *
     * @throws AgentException
     */
    public function unblock(IpBlock $block, ?User $by = null, string $ended = 'user'): void
    {
        if ($block->isActive()) {
            // Fail2ban 的封禁存放在 Fail2ban 自己的表中。
            $block->source === 'fail2ban'
                ? $this->agent->call('fail2ban.unban', ['jail' => (string) $block->kind, 'address' => $block->address], config('cpx.agent.job_timeout'))
                : $this->agent->call('firewall.unblock', ['address' => $block->address], config('cpx.agent.job_timeout'));
            $block->update(['removed_at' => now(), 'ended' => $ended, 'removed_by' => $by?->id]);

            return;
        }
        $block->update(['removed_at' => $block->removed_at ?? now()]);
    }

    /**
     * 撤销 unblock()：封禁会恢复，直到它本应结束的时间。
     * 其时间已过时返回 null。
     *
     * @throws AgentException
     */
    public function reblock(IpBlock $block): ?IpBlock
    {
        return $this->reblockMany([$block]) === 1 ? $block->refresh() : null;
    }

    // --- 列表 ---------------------------------------------------------

    /**
     * 读取粘贴的列表并说明封禁它将产生什么结果，但不实际封禁。被跳过的条目
     * 会以文字（message）和代码（why）说明原因：invalid、cloudflare、
     * mine、own、allowed 或 overlap。
     *
     * @param  list<string>  $protect  必须保持可访问的地址，例如调用者自己的地址
     * @return array{new: list<string>, update: Collection<int, IpBlock>, skipped: list<array{text: string, message: string, why: string}>, over: bool}
     */
    public function inspect(string $text, array $protect = []): array
    {
        $allowed = AddressRanges::of(IpAllow::pluck('address'));
        $own = IpAllows::serverAddresses($this->agent);
        // 只取每个生效中封禁的地址和来源：数量可能多达数万。
        $known = [];
        $whole = [];
        foreach (IpBlock::active()->toBase()->get(['address', 'source']) as $row) {
            $known[$row->address] = true;
            if ($row->source !== 'fail2ban') {
                $whole[$row->address] = true;
            }
        }
        $blocked = AddressRanges::of(array_keys($whole));
        $listed = AddressRanges::of([]);

        $new = [];
        $again = [];
        $skipped = [];
        $taken = 0;
        foreach (AddressList::parse($text) as $entry) {
            $address = $entry['address'];
            $problem = $address === null ? null : $this->problem($address, $protect, $allowed, $own);
            $message = match (true) {
                $address === null => (string) $entry['error'],
                $problem !== null => self::reason($problem),
                default => null,
            };
            $why = $address === null ? 'invalid' : ($problem[0] ?? null);
            // 防火墙中不存在两条相互重叠的封禁。
            if ($message === null && ($other = $blocked->overlapping($address)) !== null) {
                $message = __('overlaps :other, which is blocked; lift that block first', ['other' => $other]);
                $why = 'overlap';
            }
            if ($message === null && ($other = $listed->overlapping($address)) !== null) {
                $message = __('overlaps :other in the same list', ['other' => $other]);
                $why = 'overlap';
            }
            if ($message !== null) {
                $skipped[] = ['text' => $entry['text'], 'message' => $message, 'why' => (string) $why];

                continue;
            }
            // 超出上限的列表会被整体拒绝；后续内容无需再与之比较。
            if (++$taken <= self::MAX_BATCH) {
                $listed->add($address);
            }
            if (isset($known[$address])) {
                $again[] = $address;
            } else {
                $new[] = $address;
            }
        }

        // 已处于封禁状态的行，按列表中的顺序排列。
        $rows = [];
        foreach (array_chunk($again, 1000) as $chunk) {
            foreach (IpBlock::active()->whereIn('address', $chunk)->orderBy('id')->get() as $block) {
                $rows[$block->address][] = $block;
            }
        }
        $update = [];
        foreach ($again as $address) {
            array_push($update, ...($rows[$address] ?? []));
        }

        return ['new' => $new, 'update' => new Collection($update), 'skipped' => $skipped, 'over' => $taken > self::MAX_BATCH];
    }

    /**
     * 以相同的时长封禁一组地址，只向 agent 发起一次调用。已封禁的地址会
     * 获得新的时长和原因；无法封禁的地址会被跳过并报告。
     *
     * @param  list<string>  $addresses
     * @param  int|null  $minutes  null 或 0：直到手动解除
     * @param  list<string>  $protect  必须保持可访问的地址，例如调用者自己的地址
     * @return Outcome
     *
     * @throws MonitorException 列表过长或时长不被允许时
     * @throws AgentException agent 无法封禁时；此时不会保存任何内容
     */
    public function blockMany(array $addresses, ?int $minutes, string $reason = '', ?User $by = null, string $source = 'panel', array $protect = []): array
    {
        $minutes = self::length($minutes, $source);
        $items = [];
        $skipped = [];
        foreach (AddressList::parse(implode("\n", $addresses)) as $entry) {
            if ($entry['address'] === null) {
                $skipped[] = ['text' => $entry['text'], 'message' => (string) $entry['error']];
            } else {
                $items[] = ['address' => $entry['address'], 'minutes' => $minutes, 'reason' => $reason, 'site_id' => null, 'kind' => null, 'keep' => false];
            }
        }
        if (count($items) > self::MAX_BATCH) {
            throw new MonitorException(__('At most :n addresses can be blocked at once; the list holds :count.', ['n' => number_format(self::MAX_BATCH, 0, ',', '.'), 'count' => number_format(count($items), 0, ',', '.')]));
        }

        return $this->apply($items, $by, $source, $protect, $skipped);
    }

    /**
     * 解除多个封禁：防火墙的按每 MAX_BATCH 个一次调用，Fail2ban 的封禁
     * 逐个处理。已过期的封禁会被跳过。返回被解除的封禁 id。
     *
     * @param  iterable<IpBlock>  $blocks
     * @param  string  $ended  结束方式，供历史记录使用
     * @return list<int>
     *
     * @throws AgentException 没有任何封禁可解除时
     */
    public function unblockMany(iterable $blocks, ?User $by = null, string $ended = 'user'): array
    {
        $active = (new Collection($blocks))->filter(fn (IpBlock $b) => $b->isActive());
        $done = [];
        $mark = ['removed_at' => now(), 'ended' => $ended, 'removed_by' => $by?->id];
        foreach ($active->where('source', '!=', 'fail2ban')->chunk(self::MAX_BATCH) as $chunk) {
            $this->agent->call('firewall.unblock.many', ['addresses' => $chunk->pluck('address')->unique()->values()->all()], config('cpx.agent.job_timeout'));
            IpBlock::whereKey($chunk->modelKeys())->update($mark);
            $done = [...$done, ...$chunk->modelKeys()];
        }
        $failure = null;
        foreach ($active->where('source', 'fail2ban') as $ban) {
            try {
                $this->agent->call('fail2ban.unban', ['jail' => (string) $ban->kind, 'address' => $ban->address], config('cpx.agent.job_timeout'));
            } catch (AgentException $e) {
                // 其余封禁仍会被解除；此封禁继续留在列表中。
                $failure = $e;

                continue;
            }
            $ban->update($mark);
            $done[] = $ban->id;
        }
        if ($done === [] && $failure !== null) {
            throw $failure;
        }

        return $done;
    }

    /**
     * 撤销 unblockMany()：每个封禁作为同一行恢复，持续其剩余时间。
     * 时间已过的封禁保持过期；若其地址此后又被封禁（由 Cpx AI、Fail2ban
     * 或手动操作），也保持过期：以较新的封禁为准。返回恢复的数量。
     *
     * @param  iterable<IpBlock>  $blocks
     *
     * @throws AgentException
     */
    public function reblockMany(iterable $blocks): int
    {
        $blocks = new Collection($blocks);
        $back = ['removed_at' => null, 'ended' => null, 'removed_by' => null];
        $count = 0;
        $rows = [];
        // 当前生效的封禁：整台服务器按地址、Fail2ban 封禁按 jail 记录。
        $now = IpBlock::active()->whereIn('address', $blocks->pluck('address')->unique()->values()->all())->get()
            ->mapWithKeys(fn (IpBlock $b) => [($b->source === 'fail2ban' ? $b->kind : '').'|'.$b->address => true]);
        foreach ($blocks as $block) {
            if ($block->removed_at === null || $block->expires_at?->isPast()
                || $now->has(($block->source === 'fail2ban' ? $block->kind : '').'|'.$block->address)) {
                continue;
            }
            if ($block->source !== 'fail2ban') {
                $rows[$block->address] = $block;

                continue;
            }
            try {
                $this->agent->call('fail2ban.ban', ['jail' => (string) $block->kind, 'address' => $block->address], config('cpx.agent.job_timeout'));
            } catch (AgentException) {
                continue;
            }
            $block->update($back);
            $count++;
        }
        foreach (array_chunk($rows, self::MAX_BATCH, true) as $chunk) {
            $answer = (array) $this->agent->call('firewall.block.many', ['items' => array_values(array_map(fn (IpBlock $b) => [
                'address' => $b->address, 'seconds' => self::secondsLeft($b->expires_at), 'reason' => self::agentText((string) $b->reason),
            ], $chunk))], config('cpx.agent.job_timeout'));
            foreach ($answer['blocked'] ?? [] as $blocked) {
                if (isset($chunk[(string) $blocked['address']])) {
                    $chunk[(string) $blocked['address']]->update($back);
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * 为生效中的封禁设置新的时长，从当前时间起算。封禁者和原因保持不变。
     * Fail2ban 封禁只关闭被攻击服务的端口，并按 Fail2ban 的计时结束，
     * 因此这里会改为整个服务器级别的封禁。
     *
     * @param  iterable<IpBlock>  $blocks
     * @param  int|null  $minutes  null 或 0：直到手动解除
     * @param  list<string>  $protect  必须保持可访问的地址，例如调用者自己的地址：对其中某个地址的封禁仍由 Fail2ban 处理
     * @return Outcome
     *
     * @throws MonitorException
     * @throws AgentException
     */
    public function changeDuration(iterable $blocks, ?int $minutes, ?User $by = null, array $protect = []): array
    {
        $minutes = self::length($minutes, 'panel');
        $items = [];
        foreach ($blocks as $block) {
            if ($block->isActive()) {
                $items[] = ['address' => $block->address, 'minutes' => $minutes, 'reason' => (string) $block->reason,
                    'site_id' => $block->source === 'fail2ban' ? null : $block->site_id, 'kind' => null, 'keep' => true];
            }
        }

        return $this->apply($items, $by, 'panel', $protect);
    }

    /**
     * 历史记录中的“再次封禁”：重新封禁已结束封禁的地址，每个都按之前
     * 被封禁的时长。已经再次被封禁的地址会被跳过。
     *
     * @param  iterable<IpBlock>  $ended
     * @param  list<string>  $protect
     * @return Outcome
     *
     * @throws AgentException
     */
    public function blockAgain(iterable $ended, ?User $by = null, array $protect = []): array
    {
        $ended = (new Collection($ended))->reject(fn (IpBlock $b) => $b->isActive());
        $blocked = IpBlock::active()->where('source', '!=', 'fail2ban')->whereIn('address', $ended->pluck('address')->unique()->all())->pluck('address')->flip();
        $items = [];
        foreach ($ended as $block) {
            if (! $blocked->has($block->address)) {
                // 封禁的 jail 名并不是整机封禁的原因代码。
                $items[] = ['address' => $block->address, 'minutes' => $block->minutes(), 'reason' => (string) $block->reason,
                    'site_id' => $block->site_id, 'kind' => $block->source === 'fail2ban' ? null : $block->kind, 'keep' => false];
            }
        }

        return $this->apply($items, $by, 'panel', $protect);
    }

    /**
     * 撤销 blockMany() 和 changeDuration() 对已有封禁所做的改动：每个封禁
     * 恢复原有内容，并保留其剩余时间。到此刻已应结束的则直接结束。
     *
     * @param  array<int, Snapshot>  $previous  上述方法返回的快照
     *
     * @throws AgentException
     */
    public function restore(array $previous): int
    {
        $over = new Collection;
        $rows = [];
        foreach (IpBlock::whereKey(array_keys($previous))->get() as $block) {
            if ($block->isActive() && $block->source !== 'fail2ban') {
                $until = $previous[$block->id]['expires_at'] !== null ? Carbon::parse($previous[$block->id]['expires_at']) : null;
                $until?->isPast() ? $over->push($block) : $rows[$block->address] = $block;
            }
        }
        $apply = fn (IpBlock $b) => $b->update([...$previous[$b->id], 'expires_at' => $previous[$b->id]['expires_at'] !== null ? Carbon::parse($previous[$b->id]['expires_at']) : null]);
        foreach ($over->chunk(self::MAX_BATCH) as $chunk) {
            $this->agent->call('firewall.unblock.many', ['addresses' => $chunk->pluck('address')->values()->all()], config('cpx.agent.job_timeout'));
            $chunk->each($apply);
        }
        $count = $over->count();
        foreach (array_chunk($rows, self::MAX_BATCH, true) as $chunk) {
            $answer = (array) $this->agent->call('firewall.block.many', ['items' => array_values(array_map(fn (IpBlock $b) => [
                'address' => $b->address,
                'seconds' => self::secondsLeft($previous[$b->id]['expires_at'] !== null ? Carbon::parse($previous[$b->id]['expires_at']) : null),
                'reason' => self::agentText((string) $previous[$b->id]['reason']),
            ], $chunk))], config('cpx.agent.job_timeout'));
            foreach ($answer['blocked'] ?? [] as $blocked) {
                if (isset($chunk[(string) $blocked['address']])) {
                    $apply($chunk[(string) $blocked['address']]);
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * 将允许封禁的条目交给 agent，并为每个实际封禁的地址写入一行记录。
     * agent 处理失败的批次不会保存任何内容。
     *
     * @param  list<Item>  $items
     * @param  list<string>  $protect
     * @param  list<array{text: string, message: string}>  $skipped  调用方已排除的条目
     * @return Outcome
     *
     * @throws AgentException
     */
    private function apply(array $items, ?User $by, string $source, array $protect, array $skipped = []): array
    {
        $out = ['blocks' => new Collection, 'created' => [], 'previous' => [], 'replaced' => [], 'skipped' => $skipped];
        $allowed = AddressRanges::of(IpAllow::pluck('address'));
        $ok = [];
        foreach ($items as $item) {
            $problem = $this->problem($item['address'], $protect, $allowed, []);
            if ($problem !== null) {
                $out['skipped'][] = ['text' => $item['address'], 'message' => self::reason($problem)];
            } else {
                // 两个被选中的行可能是同一个地址（一条整机封禁和一条 Fail2ban 封禁）。
                $ok[$item['address']] ??= $item;
            }
        }
        foreach (array_chunk(array_values($ok), self::MAX_BATCH) as $chunk) {
            $answer = (array) $this->agent->call('firewall.block.many', ['items' => array_map(fn (array $i) => [
                'address' => $i['address'], 'seconds' => ($i['minutes'] ?? 0) * 60, 'reason' => self::agentText($i['reason']),
            ], $chunk)], config('cpx.agent.job_timeout'));
            $left = [];
            foreach ($answer['skipped'] ?? [] as $s) {
                $left[(string) $s['address']] = true;
                $out['skipped'][] = ['text' => (string) $s['address'], 'message' => self::agentReason((string) ($s['error'] ?? ''))];
            }
            // agent 按请求顺序返回，不含其跳过的条目。
            $asked = array_values(array_filter($chunk, fn (array $i) => ! isset($left[$i['address']])));
            $blocked = array_values((array) ($answer['blocked'] ?? []));
            if (count($asked) !== count($blocked)) {
                $byAddress = array_column($chunk, null, 'address');
                $asked = array_map(fn ($b) => $byAddress[(string) $b['address']] ?? null, $blocked);
            }
            $addresses = array_map(fn ($b) => (string) $b['address'], $blocked);
            $existing = IpBlock::active()->where('source', '!=', 'fail2ban')->whereIn('address', $addresses)->orderBy('id')->get()->keyBy('address');
            DB::transaction(function () use ($asked, $addresses, $existing, $by, $source, &$out) {
                foreach ($addresses as $k => $address) {
                    $item = $asked[$k];
                    if ($item === null) {
                        continue;
                    }
                    $expires = $item['minutes'] ? now()->addMinutes($item['minutes']) : null;
                    $row = $existing[$address] ?? null;
                    if ($row !== null) {
                        $out['previous'][$row->id] = self::snapshot($row);
                        $row->update($item['keep'] ? ['expires_at' => $expires] : [
                            'reason' => $item['reason'] !== '' ? mb_substr($item['reason'], 0, 200) : null, 'site_id' => $item['site_id'],
                            'kind' => $item['kind'], 'source' => $source, 'user_id' => $by?->id, 'expires_at' => $expires,
                        ]);
                    } else {
                        $row = IpBlock::create([
                            'address' => $address, 'reason' => $item['reason'] !== '' ? mb_substr($item['reason'], 0, 200) : null,
                            'site_id' => $item['site_id'], 'kind' => $item['kind'], 'source' => $source, 'user_id' => $by?->id, 'expires_at' => $expires,
                        ]);
                        $out['created'][] = $row->id;
                    }
                    $out['blocks']->push($row);
                }
            });
            // 这些地址现在已被整机封禁；Fail2ban 对单个端口的封禁已结束。
            foreach (IpBlock::active()->where('source', 'fail2ban')->whereIn('address', $addresses)->get() as $ban) {
                try {
                    $this->agent->call('fail2ban.unban', ['jail' => (string) $ban->kind, 'address' => $ban->address], config('cpx.agent.job_timeout'));
                } catch (AgentException) {
                    continue; // 仍被封禁，仍会列出
                }
                $ban->update(['removed_at' => now(), 'ended' => 'replaced', 'removed_by' => $by?->id]);
                $out['replaced'][] = $ban->id;
            }
        }

        return $out;
    }

    /**
     * @return Snapshot
     */
    private static function snapshot(IpBlock $block): array
    {
        return [
            'expires_at' => $block->expires_at?->toIso8601String(), 'reason' => $block->reason, 'source' => $block->source,
            'user_id' => $block->user_id, 'kind' => $block->kind, 'site_id' => $block->site_id,
        ];
    }

    /**
     * 距离 $until 的秒数，供 agent 使用；没有结束时间时为 0。
     */
    private static function secondsLeft(?Carbon $until): int
    {
        return $until === null ? 0 : max(60, (int) ceil(now()->diffInSeconds($until)));
    }

    /**
     * agent 只接收 200 字节的原因文本。
     */
    private static function agentText(string $reason): string
    {
        return mb_strcut($reason, 0, 200);
    }

    /**
     * @throws MonitorException
     */
    private static function length(?int $minutes, string $source): ?int
    {
        $minutes = $minutes ?: null;
        if ($minutes !== null && ($minutes < 1 || $minutes > 525600)) {
            throw new MonitorException(__('The duration must be between 1 minute and 1 year.'));
        }
        if ($source === 'ai' && ($minutes === null || $minutes > self::AI_MAX_MINUTES)) {
            throw new MonitorException(__('AI can block an address for 24 hours at most.'));
        }

        return $minutes;
    }

    /**
     * 面板自身拒绝封禁 $address 的原因：Cloudflare 代理地址、调用者自己的
     * 连接、服务器自身地址或允许清单。没有阻碍时返回 null。
     *
     * @param  list<string>  $protect
     * @param  AddressRanges  $allowed  允许清单
     * @param  list<string>  $own
     * @return array{0: string, 1?: string}|null
     */
    private function problem(string $address, array $protect, AddressRanges $allowed, array $own): ?array
    {
        // 落在 Cloudflare 的某个网段内，或包含该网段的前缀。
        self::$cloudflare ??= AddressRanges::of(DnsCheck::CLOUDFLARE);
        if (self::$cloudflare->covering($address) !== null || self::$cloudflare->overlapping($address) !== null) {
            return ['cloudflare'];
        }
        foreach ($protect as $mine) {
            if ($mine !== '' && self::contains($address, $mine)) {
                return ['mine'];
            }
        }
        foreach ($own as $server) {
            if (self::contains($address, $server)) {
                return ['own'];
            }
        }
        // 前缀只有被范围不窄于它的条目允许才算允许。
        $entry = $allowed->covering($address);

        return $entry !== null ? ['allowed', $entry] : null;
    }

    /**
     * problem() 以接在列表中地址之后的方式表述。
     *
     * @param  array{0: string, 1?: string}  $problem
     */
    private static function reason(array $problem): string
    {
        return match ($problem[0]) {
            'cloudflare' => __('is one of Cloudflare\'s proxy addresses; blocking it would block every visitor who comes through Cloudflare'),
            'mine' => __('is the address you are connected from; blocking it would lock you out of the panel'),
            'own' => __('is the server\'s own address'),
            default => __('is on the allowed list (:entry)', ['entry' => $problem[1] ?? '']),
        };
    }

    /**
     * 校验地址或前缀，并按 agent 的方式书写：转为小写、清除主机位、
     * 把 IPv6 内的 IPv4 地址（::ffff:192.0.2.1）写作 IPv4、
     * 把仅含一个地址的前缀写作该地址。
     *
     * @param  bool  $allow  该地址用于允许清单，只会影响措辞
     *
     * @throws MonitorException
     */
    public static function normalize(string $address, bool $allow = false): string
    {
        [$normal, $flaw] = self::read($address);
        if ($normal !== null) {
            return $normal;
        }
        throw new MonitorException(match ($flaw) {
            'address' => __('":address" is not an IP address.', ['address' => trim($address)]),
            'range' => __('":address" is not a valid address range.', ['address' => trim($address)]),
            'wide' => $allow
                ? __('The range is too wide: at most a /16 (IPv4) or a /48 (IPv6) can be allowed.')
                : __('The range is too wide: at most /16 (IPv4) or /48 (IPv6) can be blocked.'),
            default => $allow
                ? __('The server\'s own local addresses cannot be allowed.')
                : __('The server\'s own local addresses cannot be blocked.'),
        });
    }

    /**
     * 列表条目存在的问题，以接在该条目之后的方式表述；
     * 当它是可封禁的地址或前缀时返回 null。
     */
    public static function flaw(string $address): ?string
    {
        return match (self::read($address)[1]) {
            null => null,
            'address' => __('is not an IP address'),
            'range' => __('is not a valid address range'),
            'wide' => __('the range is too wide (/16 at most, /48 for IPv6)'),
            default => __('is a local address of the server'),
        };
    }

    /**
     * @return array{0: ?string, 1: ?string} agent 书写形式的地址，或存在的问题：address、range、wide、local
     */
    private static function read(string $address): array
    {
        $address = trim($address);
        [$ip, $bits] = array_pad(explode('/', $address, 2), 2, null);
        $packed = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if ($packed === false) {
            return [null, 'address'];
        }
        $mapped = strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff");
        $v4 = strlen($packed) === 4 || $mapped;
        $max = $v4 ? 32 : 128;
        if ($bits !== null && (! ctype_digit($bits) || strlen($bits) > 3 || (int) $bits > ($mapped ? 128 : $max) || ($mapped && (int) $bits < 96))) {
            return [null, 'range'];
        }
        if ($mapped) {
            $packed = substr($packed, 12);
            $bits = $bits === null ? null : (string) ((int) $bits - 96);
        }
        $bits = $bits === null ? $max : (int) $bits;
        if ($bits < ($v4 ? 16 : 48)) {
            return [null, 'wide'];
        }
        $packed = self::mask($packed, $bits);
        $text = (string) inet_ntop($packed);
        if (self::contains('127.0.0.0/8', $text) || in_array($text, ['::1', '0.0.0.0', '::'], true)) {
            return [null, 'local'];
        }

        return [$bits === $max ? $text : $text.'/'.$bits, null];
    }

    /**
     * 当 $ip 落在 $prefix（一个地址或前缀）内时为 true。
     */
    public static function contains(string $prefix, string $ip): bool
    {
        [$net, $bits] = array_pad(explode('/', $prefix, 2), 2, null);
        $a = @inet_pton($net);
        $b = @inet_pton($ip);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = $bits === null ? strlen($a) * 8 : (int) $bits;

        return self::mask($a, $bits) === self::mask($b, $bits);
    }

    /**
     * 当 $prefix 完全包含 $address（本身是一个地址或前缀）时为 true：
     * 192.0.2.0/24 包含 192.0.2.7 和 192.0.2.0/25，但不包含
     * 192.0.0.0/16。
     */
    public static function covers(string $prefix, string $address): bool
    {
        [$base, $bits] = array_pad(explode('/', $address, 2), 2, null);
        $prefixBits = explode('/', $prefix, 2)[1] ?? null;

        return ($bits === null || ($prefixBits !== null && (int) $prefixBits <= (int) $bits)) && self::contains($prefix, $base);
    }

    private static function mask(string $packed, int $bits): string
    {
        $out = '';
        foreach (str_split($packed) as $i => $byte) {
            $keep = max(0, min(8, $bits - $i * 8));
            $out .= chr(ord($byte) & (0xFF << (8 - $keep)) & 0xFF);
        }

        return $out;
    }

    private static function agentMessage(string $message): string
    {
        return match (true) {
            str_contains($message, "this server's own address") => __('This is the server\'s own address; it cannot be blocked.'),
            str_contains($message, 'in the allowed list') => __('This address is on the allowed list; remove it from there before blocking it.'),
            str_contains($message, 'overlaps') => __('This address is already inside a blocked range.'),
            default => __('The address could not be blocked: :message', ['message' => $message]),
        };
    }

    /**
     * agent 跳过某批次中某个地址的原因，以接在列表中地址之后的方式表述。
     */
    private static function agentReason(string $error): string
    {
        return match (true) {
            str_contains($error, "this server's own address") => __('is the server\'s own address'),
            str_contains($error, 'in the allowed list') => __('is on the allowed list'),
            str_contains($error, 'Cloudflare') => __('is one of Cloudflare\'s proxy addresses; blocking it would block every visitor who comes through Cloudflare'),
            preg_match('/overlaps (\S+), which is already blocked/', $error, $m) === 1 => __('overlaps :other, which is blocked; lift that block first', ['other' => $m[1]]),
            preg_match('/overlaps (\S+), which is in the same list/', $error, $m) === 1 => __('overlaps :other in the same list', ['other' => $m[1]]),
            str_contains($error, 'too wide') => __('the range is too wide (/16 at most, /48 for IPv6)'),
            default => __('could not be blocked: :message', ['message' => $error]),
        };
    }
}
