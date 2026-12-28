@props(['current'])
{{-- 设置：各分区在宽屏上位于页面左侧，在窄屏上位于页面上方。 --}}
@php
    $items = [
        ['settings.general', 'sliders-horizontal', 'General'],
        ['settings.server', 'server', __('Server')],
        ['settings.notifications', 'bell', __('Notifications')],
        ['settings.admins', 'user-cog', __('Administrators')],
        ['settings.api', 'key-round', __('API keys')],
        ['settings.git', 'git-branch', __('Git providers')],
        ['settings.templates', 'package', __('Application templates')],
        ['settings.audit', 'history', __('Activity log')],
        ['settings.updates', 'refresh-cw', __('Updates')],
        ['setup', 'list-checks', __('Setup wizard')],
    ];
    $updates = count(app(\App\Services\Updates\Updates::class)->notices());
@endphp
<nav class="scroll-thin flex gap-0.5 overflow-x-auto overflow-y-hidden rounded-xl border border-line bg-surface p-2 text-[13.5px] md:sticky md:top-20 md:flex-col" aria-label="{{ __('Settings sections') }}">
    @foreach ($items as [$route, $icon, $label])
        @php $on = $current === $route; @endphp
        <a href="{{ route($route) }}" wire:navigate @if ($on) aria-current="page" @endif
           class="flex h-9 shrink-0 items-center gap-2.5 rounded-md px-3 whitespace-nowrap {{ $on ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface-2 hover:text-fg' }}">
            <x-icon :name="$icon" class="size-4" />{{ __($label) }}
            @if ($route === 'settings.updates' && $updates)
                <span class="num ml-auto rounded bg-warn/15 px-1.5 text-2xs leading-[18px] font-semibold text-warn">{{ $updates }}</span>
            @endif
        </a>
    @endforeach
</nav>
