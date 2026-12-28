@php
    use App\Livewire\Sites\SiteLogs;
    use App\Support\Bytes;
    $field = 'h-9 rounded-md border border-line bg-surface px-3 text-[13px] outline-none focus:border-accent';
@endphp
<div class="space-y-6">
    @if ($live)
        <div wire:poll.3s="refresh" hidden></div>
    @endif

    <div>
        <x-site-header :site="$site" active="logs" :tool="__('Logs')" />
        <h1 class="mt-6 text-[18px] font-semibold tracking-tight">{{ __('Logs') }}</h1>
        <p class="mt-1 text-[13px] text-muted">{{ __('Requests and errors of the site, its subdomains and redirected domains. The newest line is at the bottom.') }}</p>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
            @foreach ($kinds as $key => [$label])
                <button type="button" role="tab" wire:click="switchTab('{{ $key }}')" aria-selected="{{ $kind === $key ? 'true' : 'false' }}"
                        class="-mb-px h-12 border-b-2 whitespace-nowrap {{ $kind === $key ? 'border-accent font-medium text-fg' : 'border-transparent text-muted hover:text-fg' }}">{{ $label }}</button>
            @endforeach
        </div>
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            <label class="relative w-full sm:w-64">
                <span class="sr-only">{{ __('Filter') }}</span>
                <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
                <input type="search" wire:model.live.debounce.300ms="filter" placeholder="{{ $kind === 'access' ? __('IP, path or browser') : __('Error text') }}" class="{{ $field }} w-full pl-9">
            </label>
            <label class="flex h-9 items-center gap-2 text-[13px]">
                <input type="checkbox" wire:model.live="problems" class="size-4 accent-accent">
                {{ $kind === 'access' ? __('Only failed requests') : __('Only errors') }}
            </label>
            <select wire:model.live="count" aria-label="{{ __('Line count') }}" class="{{ $field }}">
                @foreach (SiteLogs::COUNTS as $n)
                    <option value="{{ $n }}">{{ __('Last :n lines', ['n' => $n]) }}</option>
                @endforeach
            </select>
            <div class="flex gap-2 sm:ml-auto">
                <button type="button" wire:click="$toggle('live')" @class(['flex h-9 items-center gap-2 rounded-md border px-3.5 text-[13.5px]', 'border-accent bg-accent-soft text-accent' => $live, 'border-line bg-surface hover:bg-surface-2' => ! $live])>
                    <x-icon :name="$live ? 'pause' : 'play'" class="size-3.5" />{{ $live ? __('Following live') : __('Follow live') }}
                </button>
                @if ($log && $log['exists'])
                    <a href="{{ route('sites.logs.download', ['site' => $site, 'type' => $kind]) }}" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2"><x-icon name="download" class="size-3.5" />{{ __('Download') }}</a>
                @endif
            </div>
        </div>

        @if ($error)
            <p class="px-5 py-10 text-center text-[13px] text-crit">{{ $error }}</p>
        @elseif (! $log['exists'])
            <div class="px-5 py-12 text-center">
                <p class="font-medium">{{ __('This log does not exist yet') }}</p>
                <p class="mt-1 text-[13px] text-muted">{{ __('It is created when the site gets its first request or its first error.') }}</p>
            </div>
        @elseif ($lines === [])
            <div class="px-5 py-12 text-center">
                <p class="font-medium">{{ $filter !== '' || $problems ? __('No matching lines') : __('The log is empty') }}</p>
                <p class="mt-1 text-[13px] text-muted">{{ $filter !== '' || $problems ? __('Change the filter; the search covers the last 512 KB of the log.') : __('New lines appear here as they come.') }}</p>
            </div>
        @else
            <div wire:key="log-{{ $kind }}-{{ $log['size'] }}-{{ count($lines) }}-{{ md5($filter) }}" x-data x-init="$el.scrollTop = $el.scrollHeight"
                 class="max-h-[60vh] overflow-auto bg-surface-2/50 px-5 py-3 font-mono text-[12px] leading-[1.6]">
                @foreach ($lines as $line)
                    <div @class(['break-all whitespace-pre-wrap', 'text-crit' => $line['tone'] === 'crit', 'text-warn' => $line['tone'] === 'warn'])>{{ $line['text'] }}</div>
                @endforeach
            </div>
        @endif
        @if ($log && $log['exists'])
            <p class="num border-t border-line px-5 py-3 text-2xs text-muted">
                {{ __('Showing :lines lines · File :size · :kind:live', ['lines' => count($lines), 'size' => Bytes::format($log['size']), 'kind' => $kinds[$kind][1], 'live' => $live ? __(' · refreshing every 3 seconds') : '']) }}
            </p>
        @endif
    </section>
</div>
