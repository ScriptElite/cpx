<?php

namespace App\Livewire\Security;

use App\Models\CountryBlock;
use App\Models\IpAllow;
use App\Models\IpBlock;
use App\Services\Agent\AgentException;
use App\Services\Monitor\IpBlocks;
use App\Services\Monitor\MonitorException;
use App\Services\Security\AddressGeo;
use App\Services\Security\CountryBlocks;
use App\Services\Security\IpAllows;
use App\Support\Countries;
use App\Support\Num;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * 安全 > IP 封禁：服务器不予应答的每个地址，集中在一个列表中
 * （手动封禁、由 Fail2ban 封禁、由 Cpx AI 封禁或通过
 * API 封禁），从不被封禁的地址，被拒绝的
 * 国家/地区，以及已结束的封禁。地址可以从粘贴的列表中封禁，
 * 也可以批量解除、加入允许列表或更改时长；每个操作都可以撤销。
 */
#[Layout('components.layouts.app')]
#[Title('IP blocks · Cpx')]
class IpBlocksIndex extends Component
{
    use ManagesCountries, UndoesBlocks, WithPagination;

    public const TABS = ['blocked' => 'Blocked addresses', 'allowed' => 'Allowed addresses', 'countries' => 'Countries', 'history' => 'History'];

    public const SOURCES = ['panel' => 'Manual', 'fail2ban' => 'Fail2ban', 'ai' => 'Cpx AI', 'api' => 'API'];

    /** 历史记录向前追溯的天数。 */
    public const PERIODS = [1 => 'Last 24 hours', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];

    public const PER_PAGE = 25;

    /** 粘贴对话框可接受的最长文本（字符数）：足以容纳 1,000 个带备注的地址。 */
    public const PASTE_MAX = 200_000;

    #[Url(except: 'blocked')]
    public string $tab = 'blocked';

    #[Url(except: '')]
    public string $source = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** new：最近封禁的在前；ending：最快结束的封禁在前。 */
    #[Url(except: 'new')]
    public string $sort = 'new';

    #[Url(except: 30)]
    public int $days = 30;

    /** @var list<int|string> 此标签页中已勾选行的 id；在“国家/地区”标签页中为国家/地区代码 */
    public array $selected = [];

    /** 已选中筛选列表中的每个地址，而不仅是勾选的那些。 */
    public bool $allMatching = false;

    // 封禁 IP
    public bool $pasting = false;

    public string $paste = '';

    public int $minutes = 1440;

    public string $reason = '';

    // 添加允许的地址
    public bool $allowing = false;

    public string $allowAddress = '';

    public string $allowNote = '';

    public function mount(): void
    {
        $this->tidy();
    }

    public function updated(string $name): void
    {
        if (in_array($name, ['tab', 'source', 'search', 'sort', 'days'], true)) {
            $this->tidy();
            $this->clearSelection();
            $this->resetPage();
        }
    }

    public function updatedSelected(): void
    {
        $this->allMatching = false;
    }

    /**
     * 表格头部的复选框：勾选或清除本页的行。
     */
    public function selectPage(bool $on): void
    {
        $this->allMatching = false;
        $this->selected = $on ? $this->pageIds() : [];
    }

    /**
     * “选择列表中的全部 N 个地址”：整个筛选列表，也包括
     * 未显示的页面。
     */
    public function selectAllMatching(): void
    {
        if ($this->tab === 'blocked' && $this->selected !== []) {
            $this->allMatching = true;
        }
    }

    public function clearSelection(): void
    {
        $this->selected = [];
        $this->allMatching = false;
    }

    // --- 已封禁的地址 -------------------------------------------------

    public function openPaste(?string $address = null): void
    {
        $this->reset('paste', 'reason');
        $this->minutes = 1440;
        $this->paste = $address !== null ? mb_substr(trim($address), 0, 64) : '';
        $this->resetValidation();
        $this->pasting = true;
    }

    public function saveBlocks(IpBlocks $blocks): void
    {
        $this->reason = trim($this->reason);
        $this->validate([
            'paste' => ['required', 'string', 'max:'.self::PASTE_MAX],
            'minutes' => ['required', 'integer', Rule::in(array_keys(IpBlocks::DURATIONS))],
            'reason' => ['nullable', 'string', 'max:200'],
        ], [
            'paste.required' => __('Type or paste the addresses to block.'),
            'paste.max' => self::tooMany(),
            'reason.max' => __('The reason can be 200 characters at most.'),
        ]);

        $check = $blocks->inspect($this->paste, $this->mine());
        $addresses = [...$check['new'], ...$check['update']->pluck('address')->unique()->values()->all()];
        if ($check['over']) {
            $this->addError('paste', self::tooMany());

            return;
        }
        if ($addresses === []) {
            $this->addError('paste', __('The list has no address to block.'));

            return;
        }
        try {
            $result = $blocks->blockMany($addresses, $this->minutes, $this->reason, auth()->user(), 'panel', $this->mine());
        } catch (MonitorException|AgentException $e) {
            // 没有封禁任何内容，也没有存储任何内容。
            $this->addError('paste', $e instanceof MonitorException ? $e->getMessage() : __('The addresses could not be blocked: :reason', ['reason' => self::why($e)]));

            return;
        }
        $created = count($result['created']);
        $changed = count($result['previous']);
        if ($created + $changed === 0) {
            $this->addError('paste', self::leftOut($result['skipped']) ?? __('The list has no address to block.'));

            return;
        }
        $this->pasting = false;
        $this->reset('paste', 'reason');
        $this->clearSelection();
        $this->resetPage();
        $this->done(match (true) {
            $created === 1 && $changed === 0 => __(':address was blocked.', ['address' => $result['blocks']->first()->address]),
            $changed === 0 => trans_choice(':count address was blocked.|:count addresses were blocked.', $created, ['count' => $created]),
            $created === 0 => trans_choice('The duration of :count address was changed.|The duration of :count addresses was changed.', $changed, ['count' => $changed]),
            default => __('Blocked: :created. Duration changed: :changed.', ['created' => $created, 'changed' => $changed]),
        }, ['forget' => $result['created'], 'restore' => $result['previous'], 'reblock' => $result['replaced']]);
        $this->refused = self::leftOut($result['skipped']);
    }

    public function unblock(int $id, IpBlocks $blocks): void
    {
        $block = IpBlock::find($id);
        if ($block !== null && $block->isActive()) {
            $this->lift(new Collection([$block]), $blocks);
        }
    }

    public function unblockSelected(IpBlocks $blocks): void
    {
        $this->lift($this->chosenBlocks(), $blocks);
        $this->clearSelection();
    }

    /**
     * 将选中的地址移到允许列表；其封禁随即结束。
     */
    public function allowSelected(IpAllows $allows): void
    {
        $entries = $this->chosenBlocks()->pluck('address')->unique()->map(fn (string $a) => ['address' => $a])->values()->all();
        $this->clearSelection();
        if ($entries === []) {
            return;
        }
        try {
            $result = $allows->addMany($entries, auth()->user());
        } catch (MonitorException|AgentException $e) {
            $this->refused = __('The addresses could not be added to the allowed addresses: :reason', ['reason' => self::why($e)]);

            return;
        }
        $count = count($result['allows']);
        if ($count > 0) {
            $this->done($count === 1
                ? __(':address was added to the allowed addresses.', ['address' => IpAllow::find($result['allows'][0])->address ?? ''])
                : trans_choice(':count address was added to the allowed addresses.|:count addresses were added to the allowed addresses.', $count, ['count' => $count]),
                ['unallow' => $result['allows'], 'reblock' => $result['lifted']]);
        }
        // 其中每一项都是独立的一句话。
        $this->refused = $result['skipped'] !== [] ? implode(' ', array_column($result['skipped'], 'message')) : null;
    }

    /**
     * 为选中的封禁设置新的时长，从当前时间开始计算。
     */
    public function changeSelected(int $minutes, IpBlocks $blocks): void
    {
        if (! array_key_exists($minutes, IpBlocks::DURATIONS)) {
            return;
        }
        $targets = $this->chosenBlocks();
        $this->clearSelection();
        if ($targets->isEmpty()) {
            return;
        }
        try {
            $result = $blocks->changeDuration($targets, $minutes, auth()->user(), $this->mine());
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

    // --- 允许的地址 ---------------------------------------------------

    public function openAllow(): void
    {
        $this->reset('allowAddress', 'allowNote');
        $this->resetValidation();
        $this->allowing = true;
    }

    public function saveAllow(IpAllows $allows): void
    {
        $this->allowAddress = trim($this->allowAddress);
        $this->allowNote = trim($this->allowNote);
        $this->validate([
            'allowAddress' => ['required', 'string', 'max:64'],
            'allowNote' => ['nullable', 'string', 'max:200'],
        ], [
            'allowAddress.required' => __('Enter an IP address or a range.'),
            'allowAddress.max' => __('Enter an IP address or a range.'),
            'allowNote.max' => __('The note can be 200 characters at most.'),
        ]);
        try {
            $result = $allows->add($this->allowAddress, $this->allowNote, auth()->user());
        } catch (MonitorException|AgentException $e) {
            $this->addError('allowAddress', $e instanceof MonitorException ? $e->getMessage() : __('The address could not be added: :reason', ['reason' => self::why($e)]));

            return;
        }
        $this->allowing = false;
        $this->done($result['lifted'] !== []
            ? __(':address was added to the allowed addresses and unblocked.', ['address' => $result['allow']->address])
            : __(':address was added to the allowed addresses.', ['address' => $result['allow']->address]),
            ['unallow' => [$result['allow']->id], 'reblock' => $result['lifted']]);
    }

    public function removeAllow(int $id, IpAllows $allows): void
    {
        $this->takeOff(IpAllow::whereKey($id)->get(), $allows);
    }

    public function removeAllows(IpAllows $allows): void
    {
        $rows = IpAllow::whereKey($this->ids())->get();
        $this->clearSelection();
        $this->takeOff($rows, $allows);
    }

    // --- 历史记录 -----------------------------------------------------

    /**
     * “再次封禁”：一个已结束的封禁，或选中的多个封禁，每个按其
     * 之前的封禁时长执行。
     */
    public function blockAgain(IpBlocks $blocks, ?int $id = null): void
    {
        $rows = IpBlock::ended()->whereKey($id !== null ? [$id] : $this->ids())->get();
        if ($id === null) {
            $this->clearSelection();
        }
        if ($rows->isEmpty()) {
            return;
        }
        try {
            $result = $blocks->blockAgain($rows, auth()->user(), $this->mine());
        } catch (MonitorException|AgentException $e) {
            $this->refused = __('The addresses could not be blocked: :reason', ['reason' => self::why($e)]);

            return;
        }
        $count = $result['blocks']->count();
        if ($count > 0) {
            $this->done($count === 1
                ? __(':address was blocked again.', ['address' => $result['blocks']->first()->address])
                : trans_choice(':count address was blocked again.|:count addresses were blocked again.', $count, ['count' => $count]),
                ['forget' => $result['created'], 'restore' => $result['previous'], 'reblock' => $result['replaced']]);
        }
        $this->refused = self::leftOut($result['skipped']);
    }

    public function render(IpBlocks $blocks, IpAllows $allows, AddressGeo $geo, CountryBlocks $countries): View
    {
        $own = $allows->own();
        $data = [
            'counts' => ['blocked' => IpBlock::active()->count(), 'allowed' => IpAllow::count() + count($own), 'countries' => CountryBlock::count()],
            'mine' => $this->mine()[0] ?? '',
            'server' => $own,
            'own' => [],
            'matching' => 0,
            'check' => null,
            'tooLong' => false,
        ];
        if ($this->tab === 'countries') {
            // 国家/地区不是表格中的行：无需为它们做查找。
            return view('livewire.security.ip-blocks', $this->countryData($countries) + $data + ['tooMany' => self::tooMany()]);
        }
        if ($this->tab === 'allowed') {
            $rows = $this->allowedQuery()->with('user')->orderByDesc('id')->paginate(self::PER_PAGE);
            // 服务器自身的地址排在列表末尾。
            if (! $rows->hasMorePages()) {
                $term = mb_strtolower(trim($this->search));
                $data['own'] = array_values(array_filter($own, fn (string $a) => $term === '' || str_contains($a, $term)));
                $data['ownCountries'] = $geo->lookup($data['own']);
            }
        } elseif ($this->tab === 'history') {
            $rows = $this->historyQuery()->with('user', 'remover')->orderByRaw('coalesce(removed_at, expires_at) desc')->orderByDesc('id')->paginate(self::PER_PAGE);
            $addresses = $rows->getCollection()->pluck('address')->unique()->all();
            $data['blockedNow'] = IpBlock::active()->whereIn('address', $addresses)->pluck('address')->flip();
            $known = IpAllow::all();
            $data['allowedNow'] = collect($addresses)->filter(fn (string $a) => IpAllows::match($a, $known) !== null)->flip();
        } else {
            $query = $this->blockedQuery()->with('site', 'user');
            $rows = ($this->sort === 'ending'
                ? $query->orderByRaw('expires_at is null')->orderBy('expires_at')
                : $query->orderByDesc('created_at'))->orderByDesc('id')->paginate(self::PER_PAGE);
            $data['matching'] = $rows->total();
            $data['lookup'] = $rows->total() === 0 && $this->source === '' && $this->search !== '' && IpBlocks::flaw($this->search) === null
                ? IpBlocks::normalize($this->search)
                : null;
            if ($this->pasting && trim($this->paste) !== '') {
                // 超过对话框可接受长度的文本不会在每次按键时都被解析。
                $data['tooLong'] = mb_strlen($this->paste) > self::PASTE_MAX;
                $data['check'] = $data['tooLong'] ? null : $blocks->inspect($this->paste, $this->mine());
            }
        }
        $geo->fill($rows->getCollection());

        return view('livewire.security.ip-blocks', $data + ['rows' => $rows, 'tooMany' => self::tooMany()]);
    }

    /**
     * @param  Collection<int, IpBlock>  $targets
     */
    private function lift(Collection $targets, IpBlocks $blocks): void
    {
        if ($targets->isEmpty()) {
            return;
        }
        try {
            $ids = $blocks->unblockMany($targets, auth()->user());
        } catch (AgentException $e) {
            $this->refused = __('The block could not be removed: :reason', ['reason' => self::why($e)]);

            return;
        }
        $addresses = $targets->whereIn('id', $ids)->pluck('address')->unique()->values();
        if ($addresses->isEmpty()) {
            return;
        }
        $this->done($addresses->count() === 1
            ? __(':address was unblocked.', ['address' => $addresses[0]])
            : trans_choice(':count address was unblocked.|:count addresses were unblocked.', $addresses->count(), ['count' => $addresses->count()]),
            ['reblock' => $ids]);
        if (count($ids) < $targets->count()) {
            $this->refused = __('Some Fail2ban bans could not be removed; they are still in the list.');
        }
    }

    /**
     * @param  Collection<int, IpAllow>  $rows
     */
    private function takeOff(Collection $rows, IpAllows $allows): void
    {
        if ($rows->isEmpty()) {
            return;
        }
        try {
            $entries = $allows->remove($rows);
        } catch (MonitorException|AgentException $e) {
            $this->refused = __('The address could not be removed from the allowed addresses: :reason', ['reason' => self::why($e)]);

            return;
        }
        $this->done(count($entries) === 1
            ? __(':address was removed from the allowed addresses.', ['address' => $entries[0]['address']])
            : trans_choice(':count address was removed from the allowed addresses.|:count addresses were removed from the allowed addresses.', count($entries), ['count' => count($entries)]),
            ['allow' => $entries]);
    }

    /**
     * 批量按钮作用的生效封禁：已勾选的行，或
     * 整个筛选列表。页面绘制之后才结束的封禁不
     * 包含在其中。
     *
     * @return Collection<int, IpBlock>
     */
    private function chosenBlocks(): Collection
    {
        if ($this->tab !== 'blocked') {
            return new Collection;
        }

        return ($this->allMatching ? $this->blockedQuery() : IpBlock::active()->whereKey($this->ids()))->orderBy('id')->get();
    }

    /**
     * @return Builder<IpBlock>
     */
    private function blockedQuery(): Builder
    {
        return $this->filtered(IpBlock::active());
    }

    /**
     * @return Builder<IpBlock>
     */
    private function historyQuery(): Builder
    {
        $since = now()->subDays($this->days);

        return $this->filtered(IpBlock::ended()->where(fn ($q) => $q->where('removed_at', '>=', $since)
            ->orWhere(fn ($q) => $q->whereNull('removed_at')->where('expires_at', '>=', $since))));
    }

    /**
     * 来源筛选和搜索框：地址的一部分、原因或站点名称的一部分，
     * 按代码或名称匹配的国家/地区，或某个被
     * 封禁范围包含的地址。
     *
     * @param  Builder<IpBlock>  $query
     * @return Builder<IpBlock>
     */
    private function filtered(Builder $query): Builder
    {
        $query->when($this->source !== '', fn ($q) => $q->where('source', $this->source));
        $term = mb_strtolower(trim($this->search));
        if ($term === '') {
            return $query;
        }
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
        $countries = $this->countries(IpBlock::query(), $term);
        $inside = [];
        if (IpBlocks::flaw($term) === null && ! str_contains($term, '/')) {
            $inside = IpBlock::query()->where('address', 'like', '%/%')->toBase()->distinct()->pluck('address')
                ->filter(fn (string $range) => IpBlocks::contains($range, $term))->values()->all();
        }

        return $query->where(fn ($q) => $q->where('address', 'like', $like)
            ->orWhereRaw('lower(reason) like ?', [$like])
            ->orWhereHas('site', fn ($s) => $s->where('domain', 'like', $like))
            ->when($countries !== [], fn ($q) => $q->orWhereIn('country', $countries))
            ->when($inside !== [], fn ($q) => $q->orWhereIn('address', $inside)));
    }

    /**
     * @return Builder<IpAllow>
     */
    private function allowedQuery(): Builder
    {
        $term = mb_strtolower(trim($this->search));
        if ($term === '') {
            return IpAllow::query();
        }
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
        $countries = $this->countries(IpAllow::query(), $term);

        return IpAllow::query()->where(fn ($q) => $q->where('address', 'like', $like)
            ->orWhereRaw('lower(note) like ?', [$like])
            ->when($countries !== [], fn ($q) => $q->orWhereIn('country', $countries)));
    }

    /**
     * 表中代码为 $term 或名称包含该词的
     * 国家/地区代码。
     *
     * @param  Builder<IpBlock>|Builder<IpAllow>  $query
     * @return list<string>
     */
    private function countries(Builder $query, string $term): array
    {
        return $query->whereNotNull('country')->toBase()->distinct()->pluck('country')
            ->filter(fn (string $code) => mb_strtolower($code) === $term || str_contains(Countries::fold(AddressGeo::name($code)), Countries::fold($term)))
            ->values()->all();
    }

    /**
     * @return list<int>
     */
    private function ids(): array
    {
        return array_values(array_unique(array_map('intval', $this->selected)));
    }

    /**
     * 当前显示页面上各行的 id；在“国家/地区”标签页中为
     * 各国家/地区的代码。
     *
     * @return list<int|string>
     */
    private function pageIds(): array
    {
        if ($this->tab === 'countries') {
            return $this->countryPageCodes();
        }
        $query = match ($this->tab) {
            'allowed' => $this->allowedQuery()->orderByDesc('id'),
            'history' => $this->historyQuery()->orderByRaw('coalesce(removed_at, expires_at) desc')->orderByDesc('id'),
            default => ($this->sort === 'ending'
                ? $this->blockedQuery()->orderByRaw('expires_at is null')->orderBy('expires_at')
                : $this->blockedQuery()->orderByDesc('created_at'))->orderByDesc('id'),
        };

        return $query->forPage($this->getPage(), self::PER_PAGE)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function tidy(): void
    {
        if (! isset(self::TABS[$this->tab])) {
            $this->tab = 'blocked';
        }
        if ($this->source !== '' && ! isset(self::SOURCES[$this->source])) {
            $this->source = '';
        }
        if (! in_array($this->sort, ['new', 'ending'], true)) {
            $this->sort = 'new';
        }
        if (! isset(self::PERIODS[$this->days])) {
            $this->days = 30;
        }
        $this->search = mb_substr($this->search, 0, 100);
    }

    private static function tooMany(): string
    {
        return __('At most :n addresses can be blocked at a time; split the list.', ['n' => Num::format(IpBlocks::MAX_BATCH)]);
    }
}
