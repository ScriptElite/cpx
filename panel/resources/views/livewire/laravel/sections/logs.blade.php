@php
    use App\Services\Laravel\LogParser;
    use App\Support\Badge;
    use App\Support\Bytes;
    $labels = ['emergency' => __('Emergency'), 'alert' => __('Alert'), 'critical' => __('Critical'), 'error' => __('Error'), 'warning' => __('Warning'), 'notice' => __('Notice'), 'info' => __('Info'), 'debug' => __('Debug')];
@endphp
<div>
    @if ($follow)
        <div wire:poll.5s hidden></div>
    @endif
    @if ($agentError)
        <p class="border-b border-line bg-crit-soft/40 px-5 py-2.5 text-[13px] text-crit">{{ $agentError }}</p>
    @endif
    <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
        <select wire:model.live="file" aria-label="{{ __('Log file') }}" class="h-9 rounded-md border border-line bg-surface px-2.5 font-mono text-[13px]" @disabled($files === [])>
            @forelse ($files as $f)
                <option value="{{ $f['name'] }}">{{ $f['name'] }} · {{ Bytes::format((int) $f['size']) }}</option>
            @empty
                <option value="">{{ __('No log file') }}</option>
            @endforelse
        </select>
        <select wire:model.live="level" aria-label="{{ __('Level') }}" class="h-9 rounded-md border border-line bg-surface px-2.5 text-[13.5px]">
            <option value="">{{ __('All levels') }}</option>
            <option value="error">{{ __('Error and above') }}</option>
            <option value="warning">{{ __('Warning and above') }}</option>
            <option value="info">{{ __('Info and above') }}</option>
        </select>
        <label class="ml-1 flex items-center gap-2 text-[13.5px]"><input type="checkbox" wire:model.live="follow" class="size-4 accent-[rgb(var(--accent))]">{{ __('Live follow') }}</label>
        <label class="relative ml-auto w-full sm:w-56">
            <span class="sr-only">{{ __('Search the log') }}</span>
            <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
            <input type="search" wire:model.live.debounce.400ms="search" placeholder="{{ __('Search the log') }}" class="h-9 w-full rounded-md border border-transparent bg-surface-2 pr-3 pl-9 text-[13.5px] outline-none focus:border-accent focus:bg-surface">
        </label>
    </div>
    <ul class="scroll-thin max-h-[520px] divide-y divide-line overflow-auto text-[13px]">
        @forelse ($entries as $i => $e)
            <li wire:key="log-{{ $i }}-{{ md5($e['at'].$e['message']) }}" x-data="{ open: false }" class="px-5 py-2.5">
                <div class="flex items-start gap-3">
                    <x-status-badge :status="new Badge($labels[$e['level']] ?? $e['level'], LogParser::tone($e['level']))" class="mt-0.5 shrink-0" />
                    <span class="num shrink-0 font-mono text-2xs leading-5 text-muted">{{ $e['at'] }}</span>
                    <button type="button" @click="open = ! open" class="min-w-0 flex-1 text-left font-mono text-[12.5px] break-words {{ $e['detail'] !== '' ? 'hover:text-accent' : 'cursor-default' }}">{{ \Illuminate\Support\Str::limit($e['message'], 400) }}</button>
                </div>
                @if ($hint = LogParser::mailHint($e['message'], $e['detail']))
                    <p class="mt-1.5 flex items-start gap-2 rounded-md bg-warn-soft/50 px-3 py-2 text-[13px]"><x-icon name="mail" class="mt-0.5 text-warn" /><span>{{ $hint }}@if ($canFixMail) <button type="button" wire:click="$parent.show('environment')" class="text-accent hover:underline">{{ __('Fix the mail settings') }}</button>@endif</span></p>
                @endif
                @if ($e['detail'] !== '')
                    <pre x-show="open" x-cloak class="scroll-thin mt-2 max-h-72 overflow-auto rounded-md bg-surface-2 p-3 font-mono text-[11.5px] whitespace-pre-wrap text-muted">{{ \Illuminate\Support\Str::limit($e['detail'], 20000) }}</pre>
                @endif
            </li>
        @empty
            <li class="px-5 py-10 text-center text-muted">{{ $files === [] ? __('The application has not written a log yet.') : __('No entries match this filter.') }}</li>
        @endforelse
    </ul>
    <p class="border-t border-line px-5 py-3 text-2xs text-muted">
        <x-t text="Files in :part, newest entry on top."><x-slot:part><span class="font-mono">storage/logs</span></x-slot:part></x-t>@if ($truncated) {{ __('The file is large, so only the last :bytes are shown.', ['bytes' => Bytes::format(\App\Livewire\Laravel\Sections\Logs::BYTES)]) }}@endif
        <x-t text="On new installs the log layout is :part, kept for 14 days. Error-level notifications will come with the Notifications section."><x-slot:part><span class="font-mono">daily</span></x-slot:part></x-t>
    </p>
</div>
