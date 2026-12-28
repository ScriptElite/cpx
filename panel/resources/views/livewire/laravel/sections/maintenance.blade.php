@php
    use App\Models\LaravelApp;
    use App\Support\Badge;
    $field = 'rounded-md border bg-surface outline-none focus:border-accent disabled:opacity-60';
    $nginxMode = $mode !== 'app';
@endphp
<form wire:submit="{!! $down ? 'save' : 'down' !!}">
    @if ($agentError)
        <p class="border-b border-line bg-crit-soft/40 px-5 py-2.5 text-[13px] text-crit">{{ $agentError }}</p>
    @endif
    <div class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-4 text-[13.5px]">
        <x-status-badge :status="$down ? new Badge(__('In maintenance mode'), 'warn') : new Badge(__('Application open'), 'ok')" />
        <span class="text-[13px] text-muted">
            @if ($down && $nginx)
                {{ __('Visitors see :maintenance_mode; the application, queues and scheduler keep running.', ['maintenance_mode' => $app->maintenance_mode === 'custom' ? __('the custom maintenance page') : __('the Cpx maintenance page')]) }}
            @elseif ($down)
                <x-t text="Visitors see the application's 503 page (:part)."><x-slot:part><span class="font-mono">artisan down</span></x-slot:part></x-t>
            @else
                {{ __('Zero-downtime deployments do not need maintenance mode.') }}
            @endif
        </span>
    </div>
    <div class="grid grid-cols-1 gap-x-6 gap-y-4 p-5 text-[13.5px] md:grid-cols-[230px_1fr]">
        <label for="m-mode" class="font-medium md:pt-2">{{ __('The page visitors will see') }}</label>
        <div class="max-w-xl">
            <select id="m-mode" wire:model.live="mode" @disabled($down || ! $operate) class="{{ $field }} h-9 w-full border-line px-2.5">
                <option value="cpx">{{ __('Cpx maintenance page') }}</option>
                <option value="custom">{{ __('Custom HTML') }}</option>
                <option value="app">{{ __('The application\'s own page (resources/views/errors/503.blade.php)') }}</option>
            </select>
            <p class="mt-1 text-2xs text-muted">{{ $nginxMode ? __('Nginx shows the page; the application does not stop, and allowed addresses and the bypass link see the site normally.') : __('php artisan down runs; queue workers wait too. This option has no IP allow list.') }}</p>
        </div>

        @if ($mode === 'custom')
            <label for="m-html" class="font-medium md:pt-2">{{ __('Custom page') }}</label>
            <div class="max-w-xl">
                <textarea id="m-html" wire:model="html" rows="6" spellcheck="false" @disabled(! $operate) placeholder="{{ '<!doctype html>'."\n".'<title>Down for maintenance</title>'."\n".'<h1>We are doing a quick bit of maintenance</h1>' }}"
                          class="{{ $field }} w-full px-3 py-2 font-mono text-[12.5px] {{ $errors->has('html') ? 'border-crit' : 'border-line' }}"></textarea>
                @error('html')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1 text-2xs text-muted">{{ __('Single-file HTML; images and styles must be inside the page or at another address. It is sent with the 503 status code.') }}</p>@enderror
            </div>
        @endif

        @if ($nginxMode)
            <label for="m-allow" class="font-medium md:pt-2">{{ __('Allowed IP addresses') }}</label>
            <div class="max-w-xl">
                <textarea id="m-allow" wire:model="allow" rows="3" spellcheck="false" @disabled(! $operate) placeholder="78.186.41.12&#10;10.0.0.0/24"
                          class="{{ $field }} w-full px-3 py-2 font-mono text-[13px] {{ $errors->has('allow') ? 'border-crit' : 'border-line' }}"></textarea>
                @error('allow')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else
                    <p class="mt-1 text-2xs text-muted">{{ __('One address or network per line. Visitors from these addresses see the site normally during maintenance.') }}
                        @if ($operate)<button type="button" wire:click="addMine" class="text-accent hover:underline">{{ __('Add my address (:visitor)', ['visitor' => $visitor]) }}</button>@endif
                    </p>
                @enderror
            </div>
        @endif

        <p class="font-medium md:pt-2">{{ __('Bypass link') }}</p>
        <div class="max-w-xl" x-data="{ copied: false }">
            <div class="flex gap-2">
                <input readonly value="{{ $link }}" aria-label="{{ __('Bypass link') }}" class="h-9 min-w-0 flex-1 rounded-md border border-line bg-surface-2 px-3 font-mono text-[13px]">
                <button type="button" @click="navigator.clipboard.writeText(@js($link)); copied = true; setTimeout(() => copied = false, 2000)" class="h-9 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2"><span x-show="! copied">{{ __('Copy') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span></button>
                @if (! $down && $operate)
                    <button type="button" wire:click="regenerate" class="h-9 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2">{{ __('Refresh') }}</button>
                @endif
            </div>
            @error('secret')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1 text-2xs text-muted">{{ __('Team members who open this link see the application normally during maintenance (a cookie is left in the browser).') }}</p>@enderror
        </div>
        <label for="m-retry" class="font-medium md:pt-2">{{ __('Retry time') }}</label>
        <div class="max-w-xl">
            <div class="flex items-center gap-2"><input id="m-retry" type="number" min="0" wire:model="retry" @disabled($down || ! $operate) class="{{ $field }} num h-9 w-24 px-3 {{ $errors->has('retry') ? 'border-crit' : 'border-line' }}"><span class="text-[13px] text-muted"><x-t text="seconds (:header)"><x-slot:header><span class="font-mono">Retry-After</span></x-slot:header></x-t></span></div>
            @error('retry')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
        </div>
        @if ($operate)
            <div class="flex flex-wrap gap-2 md:col-start-2">
                @if ($down)
                    <button type="button" wire:click="up" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-60">{{ __('End maintenance') }}</button>
                    @if ($nginx)<button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2 disabled:opacity-60">{{ __('Apply changes') }}</button>@endif
                @else
                    <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-warn px-3.5 text-[13.5px] font-medium text-white hover:brightness-110 disabled:opacity-60">{{ __('Put into maintenance mode') }}</button>
                @endif
            </div>
        @endif
    </div>
</form>
