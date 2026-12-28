{{-- 服务行的操作；在手机上位于名称下方。 --}}
<span class="inline-flex flex-wrap items-center gap-x-3 gap-y-1 sm:justify-end">
    @if (in_array($s['state'], ['activating', 'deactivating'], true))
        <span class="text-2xs text-muted">{{ __('Please wait') }}</span>
    @elseif ($running)
        <button type="button" wire:click="act('{{ $s['unit'] }}', 'restart')" wire:loading.attr="disabled" class="{{ $link }}">{{ __('Restart') }}</button>
        @if ($s['protected'] ?? null)
            <span class="cursor-not-allowed text-[13px] text-muted opacity-50" title="{{ $s['protected'] }}" aria-disabled="true">{{ __('Stop') }}</span>
        @else
            <button type="button" wire:click="act('{{ $s['unit'] }}', 'stop')" wire:loading.attr="disabled" class="text-[13px] text-muted hover:text-crit disabled:opacity-40">{{ __('Stop') }}</button>
        @endif
    @else
        <button type="button" wire:click="act('{{ $s['unit'] }}', 'start')" wire:loading.attr="disabled" class="{{ $link }}">{{ __('Start') }}</button>
    @endif
</span>
