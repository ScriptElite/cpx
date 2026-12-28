{{-- PHP 版本的操作；在手机上位于名称下方。 --}}
@if ($r['busy'] !== null)
    @if ($r['operation'])
        <button type="button" wire:click="show({{ $r['operation'] }})" class="{{ $link }}">{{ __('Show progress') }}</button>
    @endif
@elseif (! $r['known'])
    <span class="text-2xs text-muted">{{ __('The agent does not know this version') }}</span>
@elseif ($r['installed'])
    <span class="inline-flex flex-wrap items-center gap-x-3 gap-y-1 sm:justify-end">
        <a href="{{ route('services.php', $r['number']) }}" wire:navigate class="{{ $link }}">{{ __('Settings and extensions') }}</a>
        @if ($r['latest'])
            <button type="button" wire:click="askPhp('{{ $r['id'] }}', 'update')" @disabled($busy) title="{{ $blocker['text'] ?? '' }}" class="{{ $link }}">{{ __('Update') }}</button>
        @endif
        @if ($r['refusal'])
            <span class="cursor-not-allowed text-[13px] text-muted opacity-50" title="{{ $r['refusal'] }}" aria-disabled="true">{{ __('Remove') }}</span>
        @else
            <button type="button" wire:click="askPhp('{{ $r['id'] }}', 'remove')" @disabled($busy) class="text-[13px] text-muted hover:text-crit disabled:opacity-40">{{ __('Remove') }}</button>
        @endif
    </span>
    @if ($r['refusal'])
        <span class="mt-1 block text-2xs text-muted">{{ $r['refusal'] }}</span>
    @endif
@elseif ($r['refusal'])
    <span class="text-2xs text-muted">{{ $r['refusal'] }}</span>
@else
    <button type="button" wire:click="askPhp('{{ $r['id'] }}', 'install')" @disabled($busy) title="{{ $blocker['text'] ?? '' }}" class="{{ $link }}">{{ __('Install') }}</button>
@endif
