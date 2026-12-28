<?php

namespace App\Livewire\Security;

use App\Models\CountryBlock;
use App\Models\IpAllow;
use App\Services\Agent\AgentException;
use App\Services\Monitor\MonitorException;
use App\Services\Security\CountryBlocks;
use App\Services\Security\ScopeRefused;
use App\Support\Countries;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * IP 封禁的“国家/地区”标签页：每个国家/地区在过去三十天内向
 * 站点发送的流量、用于封禁国家/地区并设置范围的对话框，
 * 以及解除封禁。访问者连接所在的国家/地区
 * 不能被封禁。
 */
trait ManagesCountries
{
    // 封禁国家/地区
    public bool $blockingCountries = false;

    /** @var list<string> 对话框中选中的国家/地区 */
    public array $countryCodes = [];

    public string $countryScope = 'web';

    /** 在“添加国家/地区…”中输入的内容。 */
    public string $countryQuery = '';

    /** 该对话框只更改范围（“更改范围”）。 */
    public bool $scopeOnly = false;

    /**
     * “封禁国家/地区”：只含一个国家/地区的对话框，或含已勾选且
     * 尚未被封禁的国家/地区的对话框。
     */
    public function openCountries(?string $code = null): void
    {
        $countries = app(CountryBlocks::class);
        if (! $this->countriesReady($countries)) {
            return;
        }
        $this->reset('countryCodes', 'countryQuery');
        foreach ($code !== null ? [$code] : $this->selected as $wanted) {
            $this->addCountry((string) $wanted);
        }
        if ($code !== null && $this->countryCodes === []) {
            // 已被封禁，或访问者连接所在地。
            return;
        }
        $this->countryScope = $countries->scope();
        $this->scopeOnly = false;
        $this->resetValidation();
        $this->blockingCountries = true;
    }

    /**
     * “更改范围”：不含国家/地区的同一对话框。
     */
    public function openScope(): void
    {
        $countries = app(CountryBlocks::class);
        if (! $this->countriesReady($countries)) {
            return;
        }
        $this->reset('countryCodes', 'countryQuery');
        $this->countryScope = $countries->scope();
        $this->scopeOnly = true;
        $this->resetValidation();
        $this->blockingCountries = true;
    }

    public function addCountry(string $code): void
    {
        $countries = app(CountryBlocks::class);
        $code = strtoupper(trim($code));
        $this->countryQuery = '';
        if (! Countries::valid($code) || in_array($code, $this->countryCodes, true)
            || in_array($code, $countries->codes(), true) || $code === $countries->home($this->mine())) {
            return;
        }
        $this->countryCodes[] = $code;
        $this->resetValidation('countryCodes');
    }

    public function dropCountry(string $code): void
    {
        $this->countryCodes = array_values(array_diff($this->countryCodes, [strtoupper(trim($code))]));
    }

    public function saveCountries(CountryBlocks $countries): void
    {
        if ($this->scopeOnly) {
            $this->saveScope($countries);

            return;
        }
        $codes = array_values(array_filter(array_map(fn ($c) => strtoupper(trim((string) $c)), $this->countryCodes), Countries::valid(...)));
        if ($codes === []) {
            $this->addError('countryCodes', __('Choose the country to block.'));

            return;
        }
        try {
            $result = $countries->block($codes, $this->countryScope, auth()->user(), $this->mine());
        } catch (ScopeRefused $e) {
            $this->addError('countryScope', $e->getMessage());

            return;
        } catch (MonitorException|AgentException $e) {
            // 没有封禁任何内容，也没有存储任何内容。
            $this->addError('countryCodes', $e instanceof MonitorException ? $e->getMessage() : __('The countries could not be blocked: :reason', ['reason' => self::why($e)]));

            return;
        }
        $blocked = $result['blocked'];
        $skipped = implode(' ', array_map(fn (array $s) => $s['text'].': '.$s['message'], $result['skipped']));
        if ($blocked === []) {
            $this->addError('countryCodes', $skipped !== '' ? $skipped : __('Choose the country to block.'));

            return;
        }
        $this->blockingCountries = false;
        $this->reset('countryCodes', 'countryQuery');
        $this->clearSelection();
        $this->done(count($blocked) === 1
            ? __(':country was blocked.', ['country' => Countries::name($blocked[0])])
            : trans_choice(':count country was blocked.|:count countries were blocked.', count($blocked), ['count' => count($blocked)]),
            ['uncountry' => $blocked, 'scope' => $result['scope'] !== $countries->scope() ? $result['scope'] : null]);
        $this->refused = $skipped !== '' ? $skipped : null;
    }

    public function unblockCountry(string $code, CountryBlocks $countries): void
    {
        $this->liftCountries([$code], $countries);
    }

    public function unblockCountries(CountryBlocks $countries): void
    {
        $codes = array_map('strval', $this->selected);
        $this->clearSelection();
        $this->liftCountries($codes, $countries);
    }

    /**
     * 标签页及其对话框所显示的内容。
     *
     * @return array<string, mixed>
     */
    protected function countryData(CountryBlocks $countries): array
    {
        $status = $countries->status();
        $home = $countries->home($this->mine());
        $blocked = CountryBlock::with('user')->get()->keyBy('code');
        $traffic = $countries->traffic();
        $data = [
            'rows' => $this->countryRows($countries, $blocked->all(), $traffic, $status['ranges'], $home),
            'status' => $status,
            'scope' => $countries->scope(),
            'home' => $home,
            'blockedCodes' => $blocked->keys()->all(),
            'chosen' => [],
            'suggestions' => [],
            'chosenTraffic' => ['requests' => 0, 'visitors' => 0],
            'allowedCount' => 0,
        ];
        if (! $this->blockingCountries) {
            return $data;
        }
        $data['chosen'] = array_values(array_filter($this->countryCodes, Countries::valid(...)));
        foreach ($data['chosen'] as $code) {
            $data['chosenTraffic']['requests'] += $traffic[$code]['requests'] ?? 0;
            $data['chosenTraffic']['visitors'] += $traffic[$code]['visitors'] ?? 0;
        }
        $taken = [...$data['chosen'], ...$blocked->keys()->all(), ...($home !== null ? [$home] : [])];
        $data['suggestions'] = array_slice(array_values(array_diff(Countries::find($this->countryQuery), $taken)), 0, 6);
        $data['allowedCount'] = IpAllow::count();

        return $data;
    }

    /**
     * 当前显示页面上国家/地区的代码，不包括访问者连接所在的
     * 那个（除非它已被封禁：此时可以勾选它以解除封禁）。
     *
     * @return list<string>
     */
    protected function countryPageCodes(): array
    {
        $countries = app(CountryBlocks::class);
        $rows = $this->countryRows($countries, CountryBlock::all()->keyBy('code')->all(), $countries->traffic(), [], $countries->home($this->mine()));

        return array_values(array_map(fn (object $r) => $r->code, array_filter($rows->items(), fn (object $r) => ! $r->home || $r->block !== null)));
    }

    public static function scopeName(string $scope): string
    {
        return $scope === 'server' ? __('the whole server') : __('websites only');
    }

    /**
     * 所有国家/地区，或搜索找到的那些：先列被封禁的
     * （最新的封禁在最前），再按最近三十天的请求数，
     * 最后按名称排序。
     *
     * @param  array<string, CountryBlock>  $blocked
     * @param  array<string, array{requests: int, visitors: int}>  $traffic
     * @param  array<string, int>  $ranges
     * @return LengthAwarePaginator<int, object>
     */
    private function countryRows(CountryBlocks $countries, array $blocked, array $traffic, array $ranges, ?string $home): LengthAwarePaginator
    {
        $term = trim($this->search);
        $names = [];
        foreach ($term === '' ? Countries::CODES : Countries::find($term) as $code) {
            $names[$code] = Countries::name($code);
        }
        $addresses = $countries->blockedAddresses();
        $rows = [];
        $place = 0;
        foreach (Countries::sorted($names) as $code => $name) {
            $rows[] = (object) [
                'id' => $code, 'code' => $code, 'name' => $name, 'place' => $place++,
                'requests' => $traffic[$code]['requests'] ?? 0,
                'visitors' => $traffic[$code]['visitors'] ?? 0,
                'addresses' => $addresses[$code] ?? 0,
                'block' => $blocked[$code] ?? null,
                'ranges' => $ranges[$code] ?? null,
                'home' => $code === $home,
            ];
        }
        // 一起被封禁的国家/地区与其他国家/地区一样按请求数排列。
        usort($rows, fn (object $a, object $b) => [$b->block !== null, $b->block?->created_at?->getTimestamp() ?? 0, $b->requests, $a->place]
            <=> [$a->block !== null, $a->block?->created_at?->getTimestamp() ?? 0, $a->requests, $b->place]);
        $page = max(1, (int) $this->getPage());

        return new LengthAwarePaginator(array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE), count($rows), self::PER_PAGE, $page);
    }

    private function saveScope(CountryBlocks $countries): void
    {
        try {
            $before = $countries->setScope($this->countryScope, $this->mine());
        } catch (MonitorException|AgentException $e) {
            $this->addError('countryScope', $e instanceof MonitorException ? $e->getMessage() : __('The scope could not be changed: :reason', ['reason' => self::why($e)]));

            return;
        }
        $this->blockingCountries = false;
        if ($before !== $this->countryScope) {
            $this->done(__('Scope changed: :scope.', ['scope' => self::scopeName($this->countryScope)]), ['scope' => $before]);
        }
    }

    /**
     * @param  list<string>  $codes
     */
    private function liftCountries(array $codes, CountryBlocks $countries): void
    {
        try {
            $lifted = $countries->unblock($codes);
        } catch (MonitorException|AgentException $e) {
            $this->refused = __('The block could not be removed: :reason', ['reason' => self::why($e)]);

            return;
        }
        if ($lifted === []) {
            return;
        }
        $this->done(count($lifted) === 1
            ? __(':country was unblocked.', ['country' => Countries::name($lifted[0]['code'])])
            : trans_choice(':count country was unblocked.|:count countries were unblocked.', count($lifted), ['count' => count($lifted)]),
            ['country' => $lifted]);
    }

    /**
     * 现在是否可以封禁国家/地区；不可以时会说明原因。
     */
    private function countriesReady(CountryBlocks $countries): bool
    {
        $status = $countries->status();
        if (! $status['reachable']) {
            $this->refused = __('The server agent cannot be reached; country blocks cannot be changed right now.');
        } elseif (! $status['loaded']) {
            $this->refused = __('The country table has not been downloaded yet; try again in a few minutes.');
        }

        return $status['reachable'] && $status['loaded'];
    }
}
