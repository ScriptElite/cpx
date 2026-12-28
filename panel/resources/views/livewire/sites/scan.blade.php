@php
    use App\Support\Badge;
    $tz = config('cpx.timezone');
    $field = 'h-9 rounded-md border bg-surface px-3 text-[13.5px] outline-none focus:border-accent';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
@endphp
<div class="space-y-6">
    @if ($running)
        <div wire:poll.3s hidden></div>
    @endif
    <div>
        <x-site-header :site="$site" active="scan" :tool="__('Security scan')" />
        <h1 class="mt-6 text-[18px] font-semibold tracking-tight">{{ __('Security scan') }}</h1>
        <p class="mt-1 max-w-3xl text-[13px] text-muted">{{ __('All of the site\'s files are scanned for malware and backdoors (web shells), files anyone can write, wrong owners, .env, .git and backup files readable from the internet, and old WordPress, Laravel and PHP versions. Uploaded files are checked at once too.') }}</p>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3 text-[13.5px]">
            @if ($running)
                <x-status-badge :status="new Badge(__('Scanning'), 'info', true)" />
                <span class="text-muted">{{ $running->scope === 'server' ? __('The whole server is being scanned.') : __('The site is being scanned.') }}</span>
            @elseif ($last)
                <span class="text-muted">{{ __('Last scan :finished_at · :last', ['finished_at' => \App\Support\When::dateTime($last->finished_at), 'last' => $last->triggerLabel()]) }}</span>
            @else
                <span class="text-muted">{{ __('This site has not been scanned yet. The server is scanned every Sunday at 03:20.') }}</span>
            @endif
            <span class="ml-auto"></span>
            @if ($tab === 'findings')
                <select wire:model.live="findingStatus" class="{{ $field }} border-line" aria-label="{{ __('Status') }}">
                    <option value="open">{{ __('Open (:open)', ['open' => $statusCounts['open'] ?? 0]) }}</option>
                    <option value="fixed">{{ __('Fixed (:fixed)', ['fixed' => $statusCounts['fixed'] ?? 0]) }}</option>
                    <option value="ignored">{{ __('Ignored (:ignored)', ['ignored' => $statusCounts['ignored'] ?? 0]) }}</option>
                </select>
                <button type="button" wire:click="scan" @disabled($running) class="{{ $primary }}"><x-icon name="scan-search" />{{ __('Scan now') }}</button>
            @else
                <button type="button" wire:click="openDeny" class="{{ $btn }}"><x-icon name="ban" />{{ __('Block a path') }}</button>
            @endif
        </div>
        <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
            @foreach ($this::TABS as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="$set('tab', @js($key))"
                        @class(['-mb-px h-11 border-b-2 whitespace-nowrap', 'border-accent font-medium text-fg' => $tab === $key, 'border-transparent text-muted hover:text-fg' => $tab !== $key])>
                    {{ $label }}{{ $key === 'blocked' && $denied ? ' ('.count($denied).')' : '' }}
                </button>
            @endforeach
        </div>

        @if ($tab === 'findings')
            @include('livewire.security.findings', ['findings' => $findings, 'showSite' => false])
        @else
            <ul class="divide-y divide-line text-[13.5px]">
                @forelse ($denied as $path)
                    <li wire:key="deny-{{ md5($path) }}" class="flex items-center gap-3 px-5 py-3 hover:bg-surface-2/60">
                        <span class="font-mono text-[13px]">{{ $path }}</span>
                        <span class="text-2xs text-muted">{{ __(':path · visitors get 403', ['path' => str_ends_with($path, '/') ? __('folder') : __('file')]) }}</span>
                        <button type="button" wire:click="allow(@js($path))" class="ml-auto text-[13px] text-muted hover:text-fg">{{ __('Unblock') }}</button>
                    </li>
                @empty
                    <li class="px-5 py-12 text-center">
                        <p class="font-medium">{{ __('No blocked paths') }}</p>
                        <p class="mt-1 text-[13px] text-muted">{{ __('If the scan finds a backup or hidden file that can be downloaded from the internet, "Block access" adds it here.') }}</p>
                    </li>
                @endforelse
            </ul>
        @endif
    </section>

    <x-modal :title="__('Block a path')" show="denying">
        <form wire:submit="saveDeny">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Block a path') }}</h2>
            <div class="p-5 text-[13.5px]">
                <label for="deny-path" class="mb-1.5 block">{{ __('Path') }}</label>
                <input id="deny-path" wire:model="denyPath" placeholder="{{ __('/backup.sql or /old/') }}" spellcheck="false" class="{{ $field }} w-full font-mono text-[13px] {{ $errors->has('denyPath') ? 'border-crit' : 'border-line' }}">
                @error('denyPath')
                    <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                @else
                    <p class="mt-1.5 text-2xs text-muted">{{ __('A path ending with / closes the whole folder. Files are not deleted; they just cannot be opened from the internet.') }}</p>
                @enderror
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('denying', false)" class="{{ $btn }}">{{ __('Cancel') }}</button>
                <button type="submit" class="{{ $primary }}">{{ __('Block') }}</button>
            </div>
        </form>
    </x-modal>
</div>
