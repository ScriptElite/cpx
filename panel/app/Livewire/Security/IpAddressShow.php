<?php

namespace App\Livewire\Security;

use App\Models\CountryBlock;
use App\Models\IpAllow;
use App\Models\IpBlock;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Monitor\IpBlocks;
use App\Services\Monitor\MonitorException;
use App\Services\Security\AddressGeo;
use App\Services\Security\AddressVisits;
use App\Services\Security\CountryBlocks;
use App\Services\Security\IpAllows;
use App\Support\Badge;
use App\Support\Load;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 安全 > IP 封禁 > 单个地址或范围：它访问过的站点
 * 及其最新请求（来自站点的访问日志，由 agent 在页面绘制后读取）、
 * 它的封禁，以及与列表相同的操作：封禁、解除封禁、设置其他时长、允许。
 */
#[Layout('components.layouts.app')]
class IpAddressShow extends Component
{
    use UndoesBlocks;

    public const TABS = ['sites' => 'Sites it visited', 'requests' => 'Latest requests', 'blocks' => 'Block history'];

    /** 最新请求所筛选的响应：某个类别，或被拒绝的请求。 */
    public const REPLIES = ['2' => '2xx', '3' => '3xx', '4' => '4xx', '5' => '5xx', '403' => '403'];

    public string $address = '';

    #[Url(except: 'sites')]
    public string $tab = 'sites';

    /** 在页面绘制之前为 false；读取日志可能需要数秒。 */
    public bool $ready = false;

    // 最新请求
    public string $site = '';

    public string $status = '';

    public string $path = '';

    // 封禁
    public bool $blocking = false;

    public int $minutes = 1440;

    public string $reason = '';

    public function mount(string $address): void
    {
        abort_if(IpBlocks::flaw($address) !== null, 404);
        $this->address = IpBlocks::normalize($address);
        if (! isset(self::TABS[$this->tab])) {
            $this->tab = 'sites';
        }
    }

    public function updatedTab(): void
    {
        if (! isset(self::TABS[$this->tab])) {
            $this->tab = 'sites';
        }
    }

    /**
     * 页面绘制完成后调用（wire:init）。
     */
    public function load(): void
    {
        $this->ready = true;
    }

    /**
     * “刷新”和“重试”：再次读取日志。
     */
    public function reload(AddressVisits $visits): void
    {
        $this->ready = true;
        try {
            $visits->for($this->address, fresh: true);
        } catch (AgentException) {
            // render() 会说明哪里出错了。
        }
    }

    /**
     * 站点行上的“查看请求”。
     */
    public function showRequests(string $domain): void
    {
        $this->tab = 'requests';
        $this->site = mb_substr($domain, 0, 253);
        $this->reset('status', 'path');
    }

    public function openBlock(): void
    {
        $this->reset('reason');
        $this->minutes = 1440;
        $this->resetValidation();
        $this->blocking = true;
    }

    public function saveBlock(IpBlocks $blocks): void
    {
        $this->reason = trim($this->reason);
        $this->validate([
            'minutes' => ['required', 'integer', Rule::in(array_keys(IpBlocks::DURATIONS))],
            'reason' => ['nullable', 'string', 'max:200'],
        ], ['reason.max' => __('The reason can be 200 characters at most.')]);
        try {
            $result = $blocks->blockMany([$this->address], $this->minutes, $this->reason, auth()->user(), 'panel', $this->mine());
        } catch (MonitorException|AgentException $e) {
            $this->addError('minutes', $e instanceof MonitorException ? $e->getMessage() : __('The address could not be blocked: :reason', ['reason' => self::why($e)]));

            return;
        }
        if ($result['blocks']->isEmpty()) {
            $this->addError('minutes', __(':address could not be blocked: :reason.', ['address' => $this->address, 'reason' => $result['skipped'][0]['message'] ?? '']));

            return;
        }
        $this->blocking = false;
        $this->done($this->minutes > 0
            ? __(':address blocked for :duration.', ['address' => $this->address, 'duration' => IpBlocks::DURATIONS[$this->minutes]])
            : __(':address blocked permanently.', ['address' => $this->address]),
            ['forget' => $result['created'], 'restore' => $result['previous'], 'reblock' => $result['replaced']]);
    }

    /**
     * 解除此地址上的封禁：全服务器封禁和
     * Fail2ban 的禁令。
     */
    public function unblock(IpBlocks $blocks): void
    {
        $active = IpBlock::active()->where('address', $this->address)->get();
        if ($active->isEmpty()) {
            return;
        }
        try {
            $ids = $blocks->unblockMany($active, auth()->user());
        } catch (AgentException $e) {
            $this->refused = __('The block could not be removed: :reason', ['reason' => self::why($e)]);

            return;
        }
        if ($ids !== []) {
            $this->done(__(':address was unblocked.', ['address' => $this->address]), ['reblock' => $ids]);
        }
    }

    /**
     * 为封禁设置新的时长，从当前时间开始计算。
     */
    public function change(int $minutes, IpBlocks $blocks): void
    {
        $active = IpBlock::active()->where('address', $this->address)->get();
        if (! array_key_exists($minutes, IpBlocks::DURATIONS) || $active->isEmpty()) {
            return;
        }
        try {
            $result = $blocks->changeDuration($active, $minutes, auth()->user(), $this->mine());
        } catch (MonitorException|AgentException $e) {
            $this->refused = __('The duration could not be changed: :reason', ['reason' => self::why($e)]);

            return;
        }
        $count = $result['blocks']->count();
        if ($count > 0) {
            $this->done(trans_choice('The duration of :count block was changed: :duration.|The duration of :count blocks was changed: :duration.', $count, ['count' => $count, 'duration' => IpBlocks::DURATIONS[$minutes]]),
                ['forget' => $result['created'], 'restore' => $result['previous'], 'reblock' => $result['replaced']]);
        }
        $this->refused = self::leftOut($result['skipped']);
    }

    public function allow(IpAllows $allows): void
    {
        try {
            $result = $allows->add($this->address, '', auth()->user());
        } catch (MonitorException|AgentException $e) {
            $this->refused = $e instanceof MonitorException ? $e->getMessage() : __('The address could not be added: :reason', ['reason' => self::why($e)]);

            return;
        }
        $this->done($result['lifted'] !== []
            ? __(':address was added to the allowed addresses and unblocked.', ['address' => $this->address])
            : __(':address was added to the allowed addresses.', ['address' => $this->address]),
            ['unallow' => [$result['allow']->id], 'reblock' => $result['lifted']]);
    }

    /**
     * 将此地址从允许列表中移除；允许
     * 更宽范围的条目仍然保留。
     */
    public function unallow(IpAllows $allows): void
    {
        $rows = IpAllow::where('address', $this->address)->get();
        if ($rows->isEmpty()) {
            return;
        }
        try {
            $entries = $allows->remove($rows);
        } catch (MonitorException|AgentException $e) {
            $this->refused = __('The address could not be removed from the allowed addresses: :reason', ['reason' => self::why($e)]);

            return;
        }
        $this->done(__(':address was removed from the allowed addresses.', ['address' => $this->address]), ['allow' => $entries]);
    }

    public function render(AddressVisits $visits, IpAllows $allows, AddressGeo $geo): View
    {
        $history = IpBlock::where('address', $this->address)->with('user', 'remover', 'site')->orderByDesc('id')->limit(100)->get();
        $active = $history->filter(fn (IpBlock $b) => $b->isActive())->values();
        $block = $active->firstWhere('source', '!=', 'fail2ban');
        $ban = $active->firstWhere('source', 'fail2ban');
        $allow = $allows->covering($this->address);
        // 包含此地址的更宽泛的封禁。
        $range = $block === null
            ? IpBlock::active()->where('source', '!=', 'fail2ban')->where('address', 'like', '%/%')->where('address', '!=', $this->address)->get()
                ->first(fn (IpBlock $b) => IpBlocks::covers($b->address, $this->address))
            : null;

        $report = null;
        $failed = null;
        if ($this->ready) {
            try {
                $report = $visits->for($this->address);
            } catch (AgentException $e) {
                $failed = self::why($e);
            }
        }
        $recent = collect($report['recent'] ?? [])->map(fn ($r) => [
            'at' => self::time($r['at'] ?? null), 'domain' => (string) ($r['domain'] ?? ''), 'method' => mb_substr((string) ($r['method'] ?? ''), 0, 12),
            'path' => (string) ($r['path'] ?? ''), 'status' => (int) ($r['status'] ?? 0), 'agent' => mb_substr((string) ($r['agent'] ?? ''), 0, 300),
        ]);
        $sites = collect($report['sites'] ?? [])->map(fn ($s) => [
            'domain' => (string) ($s['domain'] ?? ''), 'requests' => (int) ($s['requests'] ?? 0), 'denied' => (int) ($s['denied'] ?? 0),
            'top_path' => (string) ($s['top_path'] ?? ''), 'top_count' => (int) ($s['top_count'] ?? 0),
            'statuses' => collect((array) ($s['statuses'] ?? []))->map(fn ($n) => (int) $n)->sortKeys()->all(), 'last' => self::time($s['last'] ?? null),
        ])->sortByDesc('requests')->values();
        $needle = mb_strtolower(trim($this->path));

        return view('livewire.security.ip-address', [
            'history' => $history,
            'block' => $block,
            'ban' => $ban,
            'allow' => $allow,
            'range' => $range,
            'badge' => $this->badge($block, $ban, $allow, $range),
            'country' => $country = $this->country($history, $allow, $geo),
            // 即使该地址本身未被封禁，它所在的国家/地区也可能被拒绝。
            'countryBlocked' => $country !== null && CountryBlock::where('code', $country)->exists(),
            'countryScope' => app(CountryBlocks::class)->scope(),
            'isMine' => in_array($this->address, $this->mine(), true),
            'report' => $report,
            'failed' => $failed,
            'sites' => $sites,
            'known' => Site::whereIn('domain', $sites->pluck('domain')->all())->get()->keyBy('domain'),
            'recent' => $recent,
            'shown' => $recent->filter(fn (array $r) => ($this->site === '' || $r['domain'] === $this->site)
                && ($this->status === '' || str_starts_with((string) $r['status'], $this->status))
                && ($needle === '' || str_contains(mb_strtolower($r['path']), $needle)))->values(),
            'first' => self::time($report['first'] ?? null),
            'last' => self::time($report['last'] ?? null),
            // 读取到的最旧日志行：数据能追溯到多久以前。
            // 若读取被截断，它并不是日志的起点。
            'since' => ($report['truncated'] ?? false) ? null : self::time($report['since'] ?? null),
            'bans' => IpBlock::where('address', $this->address)->where('source', 'fail2ban')->count(),
        ])->title($this->address.' · Cpx');
    }

    /**
     * 该地址的状态，显示在其名称旁边。
     */
    private function badge(?IpBlock $block, ?IpBlock $ban, ?IpAllow $allow, ?IpBlock $range): Badge
    {
        return match (true) {
            $block !== null => new Badge($block->expires_at === null ? __('Blocked · permanent') : __('Blocked · :left', ['left' => mb_strtolower(Load::remaining($block->expires_at))]), 'info'),
            $range !== null => new Badge(__('Blocked'), 'info'),
            $ban !== null => new Badge(__('Fail2ban ban · :left', ['left' => mb_strtolower(Load::remaining($ban->expires_at))]), 'info'),
            $allow !== null => new Badge(__('Allowed'), 'ok'),
            default => new Badge(__('Not blocked'), 'muted'),
        };
    }

    /**
     * 该地址所在的国家/地区：取自其某一行，或只查询一次。
     *
     * @param  iterable<IpBlock>  $history
     */
    private function country(iterable $history, ?IpAllow $allow, AddressGeo $geo): ?string
    {
        foreach ($history as $row) {
            if ($row->country !== null) {
                return $row->country;
            }
        }
        if ($allow !== null && $allow->address === $this->address && $allow->country !== null) {
            return $allow->country;
        }

        return $geo->lookup([$this->address])[$this->address] ?? null;
    }

    private static function time(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
