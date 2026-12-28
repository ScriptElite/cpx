@php
    use App\Support\Badge;
    use App\Support\Num;
    use App\Support\When;
    $codes = array_map('strval', $selected);
    $tickable = array_values(array_filter($rows->items(), fn ($r) => ! $r->home));
    // 读者所在的国家没有复选框，因此不计入。
    $pageTicked = $tickable !== [] && collect($tickable)->every(fn ($r) => in_array($r->code, $codes, true));
    $toLift = count(array_intersect($codes, $blockedCodes));
    $blockedCount = count($blockedCodes);
    $ready = $status['reachable'] && $status['loaded'];
@endphp
<div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
    <button type="button" wire:click="openCountries" wire:loading.attr="disabled" wire:target="openCountries" @disabled(! $ready) class="{{ $primary }}"><x-icon name="globe" />{{ __('Block a country') }}</button>
    <button type="button" wire:click="unblockCountries" wire:loading.attr="disabled" @disabled($toLift === 0) class="{{ $btn }}">
        {{ __('Unblock') }}@if ($toLift > 0) <span class="num">({{ Num::format($toLift) }})</span>@endif
    </button>
    <label class="relative w-full sm:ml-auto sm:w-64">
        <span class="sr-only">{{ __('Search countries') }}</span>
        <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search countries') }}" spellcheck="false"
               class="h-9 w-full rounded-md border border-transparent bg-surface-2 pr-3 pl-9 text-[13.5px] outline-none focus:border-accent focus:bg-surface">
    </label>
</div>

@if (! $status['reachable'])
    <p class="flex items-start gap-2.5 border-b border-line bg-warn-soft px-5 py-2.5 text-[13px]" role="status"><x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />{{ __('The server agent cannot be reached; country blocks cannot be changed right now.') }}</p>
@elseif (! $status['loaded'])
    <p class="flex items-start gap-2.5 border-b border-line bg-warn-soft px-5 py-2.5 text-[13px]" role="status"><x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />{{ __('The country table has not been downloaded yet. The server downloads the regional internet registries\' lists in the first minutes after installation; until then no country can be blocked.') }}</p>
@endif

<div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-line px-5 py-2.5 text-[13px]">
    @if ($blockedCount > 0)
        <x-status-badge :status="new Badge(trans_choice(':count country blocked|:count countries blocked', $blockedCount, ['count' => Num::format($blockedCount)]), 'info')" />
        <p class="min-w-0 flex-1 basis-full sm:basis-0">
            @if ($scope === 'server')
                {{ __('Scope: the whole server. Sites show a 403 page; SSH, FTP, the panel and mail sign-ins are closed too. Incoming mail (25) and DNS (53) stay open.') }}
            @else
                {{ __('Scope: websites only (80, 443). A visitor from a blocked country sees a 403 page; this also holds for sites behind Cloudflare\'s proxy.') }}
            @endif
        </p>
        <button type="button" wire:click="openScope" class="whitespace-nowrap text-accent hover:underline">{{ __('Change coverage') }}</button>
    @else
        <p class="text-muted">{{ __('No country is blocked. When you block a country, visitors from addresses registered there see a 403 page on your sites.') }}</p>
    @endif
</div>

<div class="relative overflow-x-auto">
    <table class="w-full text-[13.5px] sm:min-w-[900px]">
        <thead>
            <tr class="{{ $thead }}">
                <th class="w-10 py-2.5 pl-5">
                    <input type="checkbox" class="size-4 accent-accent" aria-label="{{ __('Select every country on the page') }}" @checked($pageTicked) @disabled($tickable === [])
                           x-on:change="$wire.selectPage($event.target.checked)" wire:key="page-box-{{ $rows->currentPage() }}-{{ $pageTicked ? 1 : 0 }}">
                </th>
                <th class="{{ $th }}">{{ __('Country') }}</th>
                <th class="hidden text-right sm:table-cell {{ $th }}">{{ __('Requests (30 days)') }}</th>
                <th class="hidden text-right sm:table-cell {{ $th }}">{{ __('Visitors (30 days)') }}</th>
                <th class="hidden text-right sm:table-cell {{ $th }}">{{ __('Blocked addresses') }}</th>
                <th class="py-2.5 pr-5 pl-3 text-right font-medium sm:px-3 sm:pl-8 sm:text-left">{{ __('Status') }}</th>
                <th class="hidden w-32 sm:table-cell"><span class="sr-only">{{ __('Actions') }}</span></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-line">
            @forelse ($rows as $row)
                @php $on = in_array($row->code, $codes, true); @endphp
                <tr wire:key="country-{{ $row->code }}" @class(['bg-accent-soft/40' => $on, 'hover:bg-surface-2/60' => ! $on])>
                    <td class="py-3 pl-5 align-top sm:align-middle">
                        @if ($row->home && ! $row->block)
                            <input type="checkbox" disabled class="size-4 opacity-40" aria-label="{{ __('Select :country', ['country' => $row->name]) }}">
                        @else
                            <input type="checkbox" wire:model.live="selected" value="{{ $row->code }}" class="size-4 accent-accent" aria-label="{{ __('Select :country', ['country' => $row->name]) }}">
                        @endif
                    </td>
                    <td class="px-3 py-3">
                        <span class="inline-flex items-center gap-2 font-medium"><span class="w-7 shrink-0 rounded border border-line bg-surface-2 py-px text-center font-mono text-2xs font-medium">{{ $row->code }}</span>{{ $row->name }}</span>
                        <span class="num mt-1 block text-2xs text-muted sm:hidden">{{ __(':requests requests · :visitors visitors', ['requests' => Num::format($row->requests), 'visitors' => Num::format($row->visitors)]) }}</span>
                    </td>
                    <td class="num hidden px-3 py-3 text-right sm:table-cell">{{ Num::format($row->requests) }}</td>
                    <td class="num hidden px-3 py-3 text-right sm:table-cell">{{ Num::format($row->visitors) }}</td>
                    <td class="num hidden px-3 py-3 text-right sm:table-cell">{{ $row->addresses > 0 ? Num::format($row->addresses) : '—' }}</td>
                    <td class="py-3 pr-5 pl-3 text-right align-top sm:px-3 sm:pl-8 sm:text-left sm:align-middle">
                        @if ($row->block)
                            <span class="inline-flex flex-wrap items-center justify-end gap-x-2.5 gap-y-1 sm:justify-start">
                                <x-status-badge :status="new Badge(__('Blocked'), 'info')" />
                                <span class="num hidden text-2xs whitespace-nowrap text-muted sm:inline">{{ When::short($row->block->created_at) }}@if ($row->block->user) · {{ $row->block->user->name }}@endif</span>
                            </span>
                            @if ($row->home)
                                <span class="mt-1 flex items-center justify-end gap-1.5 text-2xs text-warn sm:justify-start"><x-icon name="triangle-alert" class="size-3.5 shrink-0" />{{ __('You are connected from here now') }}</span>
                            @endif
                            @if ($row->ranges === 0)
                                <span class="mt-1 block text-2xs text-muted">{{ __('The table has no addresses registered to this country') }}</span>
                            @endif
                        @elseif ($row->home)
                            <span class="inline-flex items-center gap-1.5 text-[13px] text-muted"><x-icon name="lock" class="size-3.5 shrink-0" />{{ __('You are connected from here now') }}</span>
                        @else
                            <span class="text-muted">—</span>
                        @endif
                    </td>
                    <td class="hidden py-3 pr-5 pl-3 text-right whitespace-nowrap sm:table-cell">
                        @if ($row->block)
                            <button type="button" wire:click="unblockCountry('{{ $row->code }}')" wire:loading.attr="disabled" class="{{ $rowAction }}">{{ __('Unblock') }}</button>
                        @elseif (! $row->home && $ready)
                            <button type="button" wire:click="openCountries('{{ $row->code }}')" class="{{ $rowAction }}">{{ __('Block') }}</button>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="px-5 py-12 text-center text-muted">{{ __('No country matches your search.') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-line px-5 py-3 text-2xs text-muted">
    <p class="min-w-0 flex-1 basis-full sm:basis-0">
        {{ __('Blocked countries first, then the countries that send the most requests. The numbers come from the site statistics.') }}
        @if ($status['updated'])
            {{ __('The country is where the address is registered (the regional internet registries\' lists, updated once a month; last: :date).', ['date' => When::short($status['updated'])]) }}
        @else
            {{ __('The country is where the address is registered (the regional internet registries\' lists, updated once a month).') }}
        @endif
        {{ __('Allowed addresses are not affected by a country block.') }}
    </p>
    @include('livewire.security.ip-blocks.pager')
</div>
