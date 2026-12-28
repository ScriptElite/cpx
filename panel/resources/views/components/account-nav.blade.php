@props(['current'])
{{-- 已登录账户自身的页面：其详情、登录信息及其 Git 账户。 --}}
<nav class="scroll-thin flex w-fit max-w-full gap-0.5 overflow-x-auto overflow-y-hidden rounded-lg border border-line bg-surface p-1 text-[13.5px]" aria-label="{{ __('Account sections') }}">
    @foreach ([['account.profile', 'user', __('Account details')], ['account.security', 'lock', __('Account security')], ['account.git', 'git-branch', __('Git accounts')]] as [$route, $icon, $label])
        @php $on = $current === $route; @endphp
        <a href="{{ route($route) }}" wire:navigate @if ($on) aria-current="page" @endif
           class="flex h-8 shrink-0 items-center gap-2 rounded-md px-3 whitespace-nowrap {{ $on ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface-2 hover:text-fg' }}">
            <x-icon :name="$icon" class="size-4" />{{ $label }}
        </a>
    @endforeach
</nav>
