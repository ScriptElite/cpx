@php
    use App\Livewire\Sites\SiteStatistics;
    use App\Services\Stats\SiteStats;
    use App\Support\Bytes;
    $num = fn (int $n) => \App\Support\Num::format($n, 0);
    $field = 'h-9 rounded-md border border-line bg-surface px-2.5 text-[13.5px] outline-none focus:border-accent';
    $fmt = fn (string $metric, int $v) => $metric === 'bytes' ? Bytes::format($v) : $num($v);
    $points = array_map(fn ($p) => [$p['label'], $p[$metric], $p['label'].': '.$fmt($metric, $p[$metric]).' '.mb_strtolower(SiteStatistics::METRICS[$metric])], $series);
    $botShare = $totals['requests'] > 0 ? (int) round($totals['bot_requests'] / $totals['requests'] * 100) : 0;
    $empty = $totals['requests'] === 0;
    [$tabLabel, $heading] = SiteStats::TABS[$tab];
@endphp
<div class="space-y-6">
    <x-site-header :site="$site" active="logs" :tool="__('Statistics')" />
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-[18px] font-semibold tracking-tight">{{ __('Statistics') }}</h1>
            <p class="mt-1 text-[13px] text-muted">{{ __('Visitors, pages and bandwidth. Cpx counts them from the site\'s access log; visitor data does not leave the server.') }}</p>
        </div>
        <label class="flex items-center gap-2 text-[13px] text-muted">
            {{ __('Period') }}
            <select wire:model.live="period" class="{{ $field }} text-fg">
                @foreach (SiteStats::PERIODS as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-line px-5 py-3 text-[13.5px]">
            <p class="num w-full min-w-0 text-muted sm:w-auto sm:flex-1">
                <x-t text=":visitors visitors · :pages page views · :requests requests · :bytes bandwidth"><x-slot:visitors><span class="font-semibold text-fg">{{ $num($totals['visitors']) }}</span></x-slot:visitors><x-slot:pages><span class="font-semibold text-fg">{{ $num($totals['pages']) }}</span></x-slot:pages><x-slot:requests><span class="font-semibold text-fg">{{ $num($totals['requests']) }}</span></x-slot:requests><x-slot:bytes><span class="font-semibold text-fg">{{ Bytes::format($totals['bytes']) }}</span></x-slot:bytes></x-t>
                @if ($totals['requests'] > 0)
                    {{ __('· bots make :bot_share% of requests', ['bot_share' => $botShare]) }}
                @endif
            </p>
            <select wire:model.live="metric" aria-label="{{ __('Shown in the chart') }}" class="{{ $field }} h-8 text-[13px]">
                @foreach (SiteStatistics::METRICS as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
        </div>

        @if ($empty)
            <div class="px-5 py-14 text-center">
                <p class="font-medium">{{ __('No statistics for this period') }}</p>
                <p class="mt-1 text-[13px] text-muted">{{ __('As the site gets visits, the numbers appear here; they update every minute.') }}</p>
            </div>
        @else
            <div class="border-b border-line px-5 pt-5 pb-4">
                <x-bar-chart :points="$points" :unit="SiteStatistics::METRICS[$metric]" />
            </div>

            <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
                @foreach (SiteStats::TABS as $key => [$label])
                    <button type="button" role="tab" wire:click="switchTab('{{ $key }}')" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                            class="-mb-px h-12 border-b-2 whitespace-nowrap {{ $tab === $key ? 'border-accent font-medium text-fg' : 'border-transparent text-muted hover:text-fg' }}">{{ $label }}</button>
                @endforeach
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[560px] text-[13.5px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ $heading }}</th>
                            @if ($tab === 'country')
                                <th class="px-3 py-2.5 text-right font-medium">{{ __('Visitors') }}</th>
                                <th class="px-3 py-2.5 text-right font-medium">{{ __('Requests') }}</th>
                            @elseif ($tab === 'referrer')
                                <th class="px-3 py-2.5 text-right font-medium">{{ __('Incoming visits') }}</th>
                            @elseif ($tab === 'page')
                                <th class="px-3 py-2.5 text-right font-medium">{{ __('Views') }}</th>
                                <th class="px-3 py-2.5 text-right font-medium">{{ __('Bandwidth') }}</th>
                            @else
                                <th class="px-3 py-2.5 text-right font-medium">{{ __('Requests') }}</th>
                                <th class="px-3 py-2.5 text-right font-medium">{{ __('Bandwidth') }}</th>
                            @endif
                            <th class="w-44 py-2.5 pr-5 pl-3 font-medium">{{ __('Share') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($items as $row)
                            <tr wire:key="item-{{ $tab }}-{{ md5($row['value']) }}" class="hover:bg-surface-2/60">
                                <td class="max-w-[22rem] truncate py-2.5 pr-3 pl-5 {{ in_array($tab, ['page', 'referrer'], true) ? 'font-mono text-[12.5px]' : '' }}" title="{{ $row['label'] }}">
                                    {{ $row['label'] }}
                                    @if ($tab === 'country' && $row['value'] !== '-')
                                        <span class="font-mono text-2xs text-muted">{{ $row['value'] }}</span>
                                    @endif
                                </td>
                                @if ($tab === 'country')
                                    <td class="num px-3 py-2.5 text-right">{{ $num($row['visitors']) }}</td>
                                    <td class="num px-3 py-2.5 text-right text-muted">{{ $num($row['requests']) }}</td>
                                @elseif ($tab === 'referrer')
                                    <td class="num px-3 py-2.5 text-right">{{ $num($row['requests']) }}</td>
                                @else
                                    <td class="num px-3 py-2.5 text-right">{{ $num($row['requests']) }}</td>
                                    <td class="num px-3 py-2.5 text-right text-muted">{{ Bytes::format($row['bytes']) }}</td>
                                @endif
                                <td class="py-2.5 pr-5 pl-3">
                                    <div class="flex items-center gap-2.5">
                                        <span class="h-1.5 w-24 overflow-hidden rounded-full bg-surface-2"><span class="block h-full rounded-full bg-muted" style="width: {{ max(1, min(100, round($row['share'] * 100))) }}%"></span></span>
                                        <span class="num text-[12.5px] text-muted">{{ \App\Support\Num::percent($row['share'] * 100, $row['share'] < 0.1 ? 1 : 0) }}</span>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-5 py-10 text-center text-[13px] text-muted">
                                    @if ($tab === 'referrer')
                                        {{ __('No visits came from another site in this period.') }}
                                    @elseif ($tab === 'bot')
                                        {{ __('No bot visits in this period.') }}
                                    @else
                                        {{ __('No records for this period.') }}
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif
        <p class="border-t border-line px-5 py-3 text-2xs text-muted">
            @if ($tab === 'country' && ! $countriesReady)
                {{ __('Country data is being prepared: countries appear once the server downloads the address lists of the regional Internet registries.') }}
            @elseif ($tab === 'country')
                {{ __('The country is where the address is registered (from the regional Internet registries\' lists, updated monthly).') }}
            @elseif ($tab === 'bot')
                {{ __('Search engines, SEO tools and automated clients. They are not counted in visitors, pages or countries.') }}
            @else
                {{ __('A visitor is counted separately each day: someone who comes on three days is three visitors in the period. Bots are not counted in visitors or pages.') }}
            @endif
        </p>
    </section>
</div>
