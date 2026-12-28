@php
    use App\Services\Monitor\IpBlocks;
    use App\Support\Load;
    use App\Support\Num;
    use App\Support\When;
    $btn = 'flex h-9 items-center gap-2 whitespace-nowrap rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:cursor-not-allowed disabled:opacity-40';
    $danger = 'flex h-9 items-center gap-2 whitespace-nowrap rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit hover:brightness-110 disabled:opacity-40';
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13.5px] outline-none focus:border-accent';
    $select = 'h-9 rounded-md border border-line bg-surface px-2.5 text-[13.5px] outline-none focus:border-accent';
    $th = 'px-3 py-2.5 font-medium';
    $thead = 'border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase';
    $counts = ['sites' => $report !== null ? $sites->count() : null, 'blocks' => $history->count() ?: null];
    $chip = fn (int $s) => $s >= 500 ? 'bg-crit-soft text-crit' : ($s >= 400 ? 'bg-warn-soft text-warn' : 'bg-surface-2 text-muted');
    $isRange = str_contains($address, '/');
@endphp
<div class="space-y-6" wire:init="load">
    <div>
        <nav class="flex flex-wrap items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
            <a href="{{ route('security.index') }}" wire:navigate class="flex items-center gap-1 hover:text-accent"><x-icon name="arrow-left" class="size-3.5" />{{ __('Security') }}</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <a href="{{ route('security.blocks') }}" wire:navigate class="hover:text-accent">{{ __('IP blocks') }}</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <span class="font-mono break-all text-fg">{{ $address }}</span>
        </nav>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
            <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2">
                <h1 class="min-w-0 font-mono text-[22px] font-semibold tracking-tight break-all">{{ $address }}</h1>
                <x-status-badge :status="$badge" />
                @if ($isMine)
                    <span class="rounded-full bg-surface-2 px-2 py-0.5 text-2xs font-medium text-muted">{{ __('Your connection') }}</span>
                @endif
            </div>
            <div class="flex flex-wrap gap-2">
                @if ($block)
                    <div class="relative" x-data="{ open: false }">
                        <button type="button" @click="open = !open" class="{{ $btn }}" aria-haspopup="true" :aria-expanded="open">{{ __('Change duration') }}<x-icon name="chevron-down" class="size-3.5 text-muted" /></button>
                        <div x-show="open" x-cloak @click.outside="open = false" class="absolute top-full left-0 z-20 mt-1 w-44 rounded-lg border border-line bg-surface py-1 text-[13.5px] shadow-lg sm:right-0 sm:left-auto">
                            @foreach (IpBlocks::DURATIONS as $m => $label)
                                <button type="button" wire:click="change({{ $m }})" @click="open = false" class="w-full px-3 py-2 text-left hover:bg-surface-2">{{ $label }}</button>
                            @endforeach
                        </div>
                    </div>
                @elseif (! $range && ! $allow)
                    <button type="button" wire:click="openBlock" class="{{ $btn }}"><x-icon name="ban" />{{ __('Block') }}</button>
                @endif
                @if (! $allow)
                    <button type="button" wire:click="allow" wire:loading.attr="disabled" class="{{ $btn }}"
                            wire:confirm="{{ __('Add this address to the allowed addresses? Its block is removed and it will not be blocked again.') }}">{{ __('Add to allowed') }}</button>
                @elseif ($allow->address === $address)
                    <button type="button" wire:click="unallow" wire:loading.attr="disabled" class="{{ $btn }}">{{ __('Remove from allowed') }}</button>
                @endif
                @if ($block || $ban)
                    <button type="button" wire:click="unblock" wire:loading.attr="disabled" class="{{ $btn }}">{{ __('Unblock') }}</button>
                @endif
            </div>
        </div>
        <p class="mt-1 max-w-3xl text-[13px] text-muted">
            @if ($block)
                {{ $block->reason
                    ? __('Blocked by :by, :when: :reason', ['by' => $block->byLabel(), 'when' => When::inSentence($block->created_at), 'reason' => $block->reason])
                    : __('Blocked by :by, :when.', ['by' => $block->byLabel(), 'when' => When::inSentence($block->created_at)]) }}
            @elseif ($range)
                <x-t text="Blocked by the range :range."><x-slot:range><a href="{{ route('security.blocks.address', $range->address) }}" wire:navigate class="font-mono text-fg hover:text-accent">{{ $range->address }}</a></x-slot:range></x-t>
            @elseif ($ban)
                {{ __('Banned by Fail2ban, :when: :reason (:reach).', ['when' => When::inSentence($ban->created_at), 'reason' => $ban->reasonLabel(), 'reach' => mb_strtolower($ban->reach())]) }}
            @elseif ($allow && $allow->address !== $address)
                <x-t text="Allowed by the range :range."><x-slot:range><span class="font-mono text-fg">{{ $allow->address }}</span></x-slot:range></x-t>
                <a href="{{ route('security.blocks', ['tab' => 'allowed']) }}" wire:navigate class="text-accent hover:underline">{{ __('Allowed addresses') }}</a>
            @elseif ($allow)
                {{ $allow->note ? __('Never blocked: :note', ['note' => $allow->note]) : __('Never blocked.') }}
            @elseif ($countryBlocked)
                {{ $countryScope === 'server'
                    ? __('The address itself is not blocked, but its country is (:country): the server answers this address only for web, DNS and incoming mail.', ['country' => \App\Support\Countries::name($country)])
                    : __('The address itself is not blocked, but its country is (:country): websites show this address a 403 page.', ['country' => \App\Support\Countries::name($country)]) }}
                <a href="{{ route('security.blocks', ['tab' => 'countries']) }}" wire:navigate class="text-accent hover:underline">{{ __('Countries') }}</a>
            @else
                {{ __('Connections from this address are accepted.') }}
            @endif
            @if ($countryBlocked && $allow)
                {{ __('Its country (:country) is blocked; being allowed, the address passes the country block.', ['country' => \App\Support\Countries::name($country)]) }}
            @endif
        </p>
    </div>

    @if ($refused)
        <div class="flex items-start gap-3 rounded-xl border border-line bg-warn-soft px-5 py-3 text-[13.5px]" role="alert">
            <x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />
            <p class="min-w-0 flex-1 break-words">{{ $refused }}</p>
            <button type="button" wire:click="$set('refused', null)" class="text-muted hover:text-fg" aria-label="{{ __('Turn off') }}"><x-icon name="x" /></button>
        </div>
    @endif

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex gap-5 overflow-x-auto border-b border-line px-5 text-[13.5px]" role="tablist">
            @foreach ($this::TABS as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="$set('tab', @js($key))"
                        @class(['-mb-px flex h-12 items-center gap-2 border-b-2 whitespace-nowrap', 'border-accent font-medium text-fg' => $tab === $key, 'border-transparent text-muted hover:text-fg' => $tab !== $key])>
                    {{ $label }}
                    @isset($counts[$key])<span class="num rounded-full bg-surface-2 px-1.5 text-2xs leading-5 font-medium text-muted">{{ Num::format($counts[$key]) }}</span>@endisset
                </button>
            @endforeach
        </div>

        {{-- 关于该地址的已知信息 --}}
        <div class="grid grid-cols-2 gap-px overflow-hidden border-b border-line bg-line lg:grid-cols-4">
            <div class="min-w-0 bg-surface px-5 py-3">
                <p class="text-2xs text-muted">{{ __('Country') }}</p>
                <div class="mt-1 text-[13.5px]"><x-country :code="$country" /></div>
                <p class="mt-0.5 text-2xs text-muted">{{ __('Country the address is registered in') }}</p>
            </div>
            <div class="min-w-0 bg-surface px-5 py-3">
                <p class="text-2xs text-muted">{{ __('Reverse DNS') }}</p>
                <div class="mt-1 text-[13.5px]">
                    @if ($report && ($report['hostname'] ?? '') !== '')
                        <span class="block truncate font-mono text-[13px]" title="{{ $report['hostname'] }}">{{ $report['hostname'] }}</span>
                    @else
                        <span class="text-muted">—</span>
                    @endif
                </div>
                <p class="mt-0.5 text-2xs text-muted">{{ $isRange ? __('Not looked up for ranges') : __('Name given by the address\'s owner') }}</p>
            </div>
            <div class="min-w-0 bg-surface px-5 py-3">
                <p class="text-2xs text-muted">{{ __('Requests to the sites') }}</p>
                <div class="mt-1 text-[13.5px]">
                    @if ($report)
                        <x-t text=":requests requests · :sites sites"><x-slot:requests><span class="num">{{ Num::format((int) ($report['requests'] ?? 0)) }}</span></x-slot:requests><x-slot:sites><span class="num">{{ Num::format($sites->count()) }}</span></x-slot:sites></x-t>
                    @else
                        <span class="text-muted">—</span>
                    @endif
                </div>
                <p class="mt-0.5 truncate text-2xs text-muted">
                    @if ($first && $last)
                        {{ __('First :first · last :last', ['first' => When::inSentence($first), 'last' => When::inSentence($last)]) }}
                    @else
                        {{ __('From the access logs') }}
                    @endif
                </p>
            </div>
            <div class="min-w-0 bg-surface px-5 py-3">
                <p class="text-2xs text-muted">{{ __('Sign-in attempts') }}</p>
                <div class="mt-1 text-[13.5px]">
                    @if ($report)
                        <x-t text=":logins site sign-ins"><x-slot:logins><span class="num">{{ Num::format((int) ($report['logins'] ?? 0)) }}</span></x-slot:logins></x-t>
                    @else
                        <span class="text-muted">—</span>
                    @endif
                </div>
                <p class="mt-0.5 text-2xs text-muted">{{ trans_choice('Fail2ban banned this address :count time|Fail2ban banned this address :count times', $bans, ['count' => Num::format($bans)]) }}</p>
            </div>
        </div>

        @if ($tab === 'blocks')
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[820px] text-[13.5px]">
                    <thead>
                        <tr class="{{ $thead }}">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Blocked by') }}</th>
                            <th class="{{ $th }}">{{ __('Reason') }}</th>
                            <th class="{{ $th }}">{{ __('Duration') }}</th>
                            <th class="{{ $th }} pr-5">{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($history as $row)
                            <tr wire:key="history-{{ $row->id }}" class="hover:bg-surface-2/60">
                                <td class="py-3 pr-3 pl-5 whitespace-nowrap">{{ $row->byLabel() }}<span class="num block text-2xs text-muted">{{ When::withTime($row->created_at) }}</span></td>
                                <td class="px-3 py-3">{{ $row->reasonLabel() ?: '—' }}<span @class(['block text-2xs text-muted', 'font-mono' => $row->source !== 'fail2ban' && $row->site !== null])>{{ $row->reach() }}</span></td>
                                <td class="num px-3 py-3 whitespace-nowrap">{{ $row->durationLabel() }}</td>
                                <td class="py-3 pr-5 pl-3 whitespace-nowrap">
                                    @if ($row->isActive())
                                        {{ __('In force') }}<span class="num block text-2xs text-muted">{{ Load::remaining($row->expires_at) }}</span>
                                    @else
                                        {{ $row->endedLabel() }}<span class="num block text-2xs text-muted">{{ When::withTime($row->endedAt()) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-5 py-12 text-center text-muted">{{ __('This address was never blocked.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('The blocks of this address in the last 90 days, newest first.') }}</p>
        @elseif (! $ready)
            <p class="flex items-center justify-center gap-2 px-5 py-12 text-[13.5px] text-muted"><x-icon name="loader-circle" class="animate-spin" />{{ __('Reading the access logs…') }}</p>
        @elseif ($failed !== null)
            <div class="px-5 py-12 text-center text-[13.5px]">
                <p class="font-medium">{{ __('The access logs could not be read') }}</p>
                <p class="mx-auto mt-1 max-w-xl text-[13px] break-words text-muted">{{ $failed }}</p>
                <button type="button" wire:click="reload" wire:loading.attr="disabled" class="{{ $btn }} mx-auto mt-3"><x-icon name="rotate-ccw" />{{ __('Try again') }}</button>
            </div>
        @elseif ($sites->isEmpty() && $recent->isEmpty() && ($report['truncated'] ?? false))
            {{-- 读取被中断：该地址可能位于未读取的部分。 --}}
            <div class="px-5 py-12 text-center text-[13.5px]">
                <p class="font-medium">{{ __('This address is not in the part that was read') }}</p>
                <p class="mx-auto mt-1 max-w-xl text-[13px] text-muted">{{ __('The logs are too large to be read in full; this address\'s requests may be in the part that was not read. You can search for the address on a site\'s log page.') }}</p>
                <button type="button" wire:click="reload" wire:loading.attr="disabled" class="{{ $btn }} mx-auto mt-3"><x-icon name="rotate-ccw" />{{ __('Try again') }}</button>
            </div>
        @elseif ($sites->isEmpty() && $recent->isEmpty())
            <div class="px-5 py-12 text-center text-[13.5px]">
                <p class="font-medium">{{ __('No requests came to the sites from this address.') }}</p>
                <p class="mx-auto mt-1 max-w-xl text-[13px] text-muted">{{ $since ? __('This address is not in the sites\' access logs. The logs start on :since; SSH, mail and panel sign-ins are not shown here.', ['since' => When::dayMonth($since)]) : __('This address is not in the sites\' access logs. SSH, mail and panel sign-ins are not shown here.') }}</p>
            </div>
        @elseif ($tab === 'requests')
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <select wire:model.live="site" aria-label="{{ __('Site') }}" class="{{ $select }} max-w-full">
                    <option value="">{{ __('All sites') }}</option>
                    @foreach ($recent->pluck('domain')->unique()->sort() as $domain)
                        <option value="{{ $domain }}">{{ $domain }}</option>
                    @endforeach
                </select>
                <select wire:model.live="status" aria-label="{{ __('Reply') }}" class="{{ $select }}">
                    <option value="">{{ __('All replies') }}</option>
                    @foreach ($this::REPLIES as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
                <label class="relative w-full sm:ml-auto sm:w-64">
                    <span class="sr-only">{{ __('Search in the path') }}</span>
                    <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
                    <input type="search" wire:model.live.debounce.300ms="path" placeholder="{{ __('Search in the path') }}" spellcheck="false"
                           class="h-9 w-full rounded-md border border-transparent bg-surface-2 pr-3 pl-9 text-[13.5px] outline-none focus:border-accent focus:bg-surface">
                </label>
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[900px] text-[13.5px]">
                    <thead>
                        <tr class="{{ $thead }}">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Time') }}</th>
                            <th class="{{ $th }}">{{ __('Site') }}</th>
                            <th class="{{ $th }}">{{ __('Requests') }}</th>
                            <th class="{{ $th }}">{{ __('Reply') }}</th>
                            <th class="{{ $th }} pr-5">{{ __('Browser') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($shown as $i => $r)
                            <tr wire:key="request-{{ $i }}" class="hover:bg-surface-2/60">
                                <td class="num py-2.5 pr-3 pl-5 whitespace-nowrap text-muted">{{ When::withTime($r['at']) }}</td>
                                <td class="px-3 py-2.5 font-mono text-[13px] whitespace-nowrap">{{ $r['domain'] }}</td>
                                <td class="max-w-80 px-3 py-2.5 font-mono text-[13px]"><span class="block truncate" title="{{ $r['path'] }}"><span class="text-muted">{{ $r['method'] }}</span> {{ $r['path'] }}</span></td>
                                <td class="px-3 py-2.5"><span class="num rounded px-1.5 py-0.5 font-mono text-2xs font-medium {{ $chip($r['status']) }}">{{ $r['status'] }}</span></td>
                                <td class="max-w-72 py-2.5 pr-5 pl-3 text-[13px] text-muted"><span class="block truncate" title="{{ $r['agent'] }}">{{ $r['agent'] !== '' ? $r['agent'] : '—' }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-5 py-12 text-center text-muted">{{ __('No request matches the filter.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-line px-5 py-3 text-2xs text-muted">
                <p class="min-w-0 flex-1 basis-full sm:basis-0">{{ trans_choice('The last :count request of this address. All of them are on the sites\' own log pages.|The last :count requests of this address, newest first. All of them are on the sites\' own log pages.', $recent->count(), ['count' => Num::format($recent->count())]) }}
                    @if ($report['truncated'] ?? false) {{ __('The logs are too large to read in full; the numbers may be incomplete.') }} @endif</p>
                <button type="button" wire:click="reload" wire:loading.attr="disabled" class="inline-flex items-center gap-1.5 text-[13px] hover:text-fg"><x-icon name="rotate-ccw" class="size-3.5" />{{ __('Refresh') }}</button>
            </div>
        @else
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[940px] text-[13.5px]">
                    <thead>
                        <tr class="{{ $thead }}">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Site') }}</th>
                            <th class="{{ $th }} text-right">{{ __('Requests') }}</th>
                            <th class="{{ $th }} text-right">{{ __('Rejected') }}</th>
                            <th class="{{ $th }}">{{ __('Most requested path') }}</th>
                            <th class="{{ $th }}">{{ __('Replies') }}</th>
                            <th class="{{ $th }}">{{ __('Last request') }}</th>
                            <th class="w-32"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($sites as $s)
                            <tr wire:key="site-{{ $s['domain'] }}" class="hover:bg-surface-2/60">
                                <td class="py-3 pr-3 pl-5 font-mono text-[13px] font-medium">
                                    @if (isset($known[$s['domain']]))
                                        <a href="{{ route('sites.show', $known[$s['domain']]) }}" wire:navigate class="hover:text-accent">{{ $s['domain'] }}</a>
                                    @else
                                        {{ $s['domain'] }}
                                    @endif
                                </td>
                                <td class="num px-3 py-3 text-right">{{ Num::format($s['requests']) }}</td>
                                <td class="num px-3 py-3 text-right">{{ Num::format($s['denied']) }}</td>
                                <td class="max-w-72 px-3 py-3"><span class="flex items-baseline gap-2"><span class="truncate font-mono text-[13px]" title="{{ $s['top_path'] }}">{{ $s['top_path'] !== '' ? $s['top_path'] : '—' }}</span><span class="num shrink-0 text-2xs text-muted">{{ trans_choice(':count request|:count requests', $s['top_count'], ['count' => Num::format($s['top_count'])]) }}</span></span></td>
                                <td class="px-3 py-3">
                                    <span class="num inline-flex flex-wrap gap-x-3 gap-y-0.5 text-[13px]">
                                        @foreach ($s['statuses'] as $code => $count)
                                            <span><span class="font-mono text-2xs text-muted">{{ $code }}</span> {{ Num::format($count) }}</span>
                                        @endforeach
                                    </span>
                                </td>
                                <td class="num px-3 py-3 whitespace-nowrap text-muted">{{ When::withTime($s['last']) }}</td>
                                <td class="py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                    <button type="button" wire:click="showRequests(@js($s['domain']))" class="text-[13px] text-muted hover:text-fg">{{ __('Show requests') }}</button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-line px-5 py-3 text-2xs text-muted">
                <p class="min-w-0 flex-1 basis-full sm:basis-0">{{ $since ? __('From the sites\' access logs, since :since.', ['since' => When::dayMonth($since)]) : __('From the sites\' access logs.') }}
                    {{ __('On sites behind the Cloudflare proxy the visitor\'s real address is counted. Rejected: requests answered with 403 because of a block, the WAF or a site rule.') }}
                    @if ($report['truncated'] ?? false) {{ __('The logs are too large to read in full; the numbers may be incomplete.') }} @endif</p>
                <button type="button" wire:click="reload" wire:loading.attr="disabled" class="inline-flex items-center gap-1.5 text-[13px] hover:text-fg"><x-icon name="rotate-ccw" class="size-3.5" />{{ __('Refresh') }}</button>
            </div>
        @endif
    </section>

    {{-- 封禁 --}}
    <x-modal :title="__('Block address')" show="blocking" size="max-w-xl">
        <form wire:submit="saveBlock">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold"><x-t text="Block :address"><x-slot:address><span class="mr-1.5 font-mono">{{ $address }}</span></x-slot:address></x-t></h2>
            <div class="grid gap-x-4 gap-y-3 p-5 text-[13.5px] sm:grid-cols-[110px_1fr]">
                <span id="block-duration" class="sm:pt-2">{{ __('Duration') }}</span>
                <div>
                    <div class="inline-flex flex-wrap divide-x divide-line overflow-hidden rounded-md border border-line text-[13.5px]" role="radiogroup" aria-labelledby="block-duration">
                        @foreach (IpBlocks::DURATIONS as $m => $label)
                            <button type="button" role="radio" aria-checked="{{ $minutes === $m ? 'true' : 'false' }}" wire:click="$set('minutes', {{ $m }})"
                                    @class(['flex h-9 items-center px-3.5', 'bg-accent-soft font-medium text-accent' => $minutes === $m, 'hover:bg-surface-2' => $minutes !== $m])>{{ $label }}</button>
                        @endforeach
                    </div>
                    @error('minutes') <p class="mt-1.5 text-[13px] break-words text-crit" role="alert">{{ $message }}</p> @enderror
                </div>
                <label for="block-reason" class="sm:pt-2">{{ __('Reason') }}</label>
                <div>
                    <input id="block-reason" wire:model="reason" maxlength="200" class="{{ $field }} {{ $errors->has('reason') ? 'border-crit' : 'border-line' }}">
                    @error('reason') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>
            </div>
            <div class="flex flex-wrap items-center justify-end gap-2 border-t border-line px-5 py-3">
                <span class="mr-auto min-w-0 basis-full text-2xs text-muted sm:flex-1 sm:basis-0">{{ __('All connections from the address (web, mail, SSH) are refused.') }}</span>
                <button type="button" wire:click="$set('blocking', false)" class="{{ $btn }}">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="saveBlock" class="{{ $danger }}"><x-icon name="ban" />{{ __('Block') }}</button>
            </div>
        </form>
    </x-modal>
</div>
