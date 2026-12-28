{{-- 组件行的操作；在手机上位于名称下方。 --}}
@if ($r['busy'] !== null)
    @if ($r['operation'])
        <button type="button" wire:click="show({{ $r['operation'] }})" class="{{ $link }}">{{ __('Show progress') }}</button>
    @endif
@elseif (! $r['known'])
    <span class="text-2xs text-muted">{{ __('The agent does not know this component') }}</span>
@elseif ($r['later'] ?? false)
    <span class="text-2xs text-muted">{{ $r['refusal'] }}</span>
@elseif ($r['installed'])
    <span class="inline-flex flex-wrap items-center gap-x-3 gap-y-1 sm:justify-end">
        @if ($r['id'] === 'modsecurity')
            <button type="button" wire:click="openSettings" @disabled($busy) class="{{ $link }}">{{ __('Settings') }}</button>
        @elseif ($r['mail'] ?? false)
            <a href="{{ route('mail.settings') }}" wire:navigate class="{{ $link }}">{{ __('Email settings') }}</a>
        @endif
        @if ($r['latest'])
            <button type="button" wire:click="ask('{{ $r['id'] }}', 'update')" @disabled($busy) title="{{ $blocker['text'] ?? '' }}" class="{{ $link }}">{{ __('Update') }}</button>
        @endif
        @if ($r['kept'] ?? null)
            <button type="button" wire:click="ask('{{ $r['id'] }}', 'remove-old')" @disabled($busy) title="{{ $blocker['text'] ?? '' }}" class="text-[13px] text-muted hover:text-crit disabled:opacity-40">{{ __('Remove old version') }}</button>
        @elseif ($r['upgrade'] ?? null)
            <button type="button" wire:click="ask('{{ $r['id'] }}', 'upgrade')" @disabled($busy) title="{{ $blocker['text'] ?? '' }}" class="{{ $link }}">{{ __('Upgrade version') }}</button>
        @endif
        @if ($r['refusal'])
            <span class="cursor-not-allowed text-[13px] text-muted opacity-50" title="{{ $r['refusal'] }}" aria-disabled="true">{{ __('Remove') }}</span>
        @else
            <button type="button" wire:click="ask('{{ $r['id'] }}', 'remove')" @disabled($busy) class="text-[13px] text-muted hover:text-crit disabled:opacity-40">{{ __('Remove') }}</button>
        @endif
    </span>
    @if ($r['refusal'])
        <span class="mt-1 block text-2xs text-muted">{{ $r['refusal'] }}</span>
    @endif
@elseif ($r['refusal'])
    <span class="text-2xs text-muted">{{ $r['refusal'] }}</span>
    @if ($r['mail'] ?? false)
        <a href="{{ route('mail.index') }}" wire:navigate class="mt-0.5 block text-2xs text-accent hover:underline">{{ __('Go to Email') }}</a>
    @endif
@else
    <button type="button" wire:click="ask('{{ $r['id'] }}', 'install')" @disabled($busy) title="{{ $blocker['text'] ?? '' }}" class="{{ $link }}">{{ __('Install') }}</button>
@endif
