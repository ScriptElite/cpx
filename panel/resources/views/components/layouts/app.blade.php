@php
    $nav = [
        [null, [
            ['dashboard', 'layout-dashboard', __('Overview')],
            ['monitor.index', 'activity', __('Live Monitor')],
            ['ai.index', 'sparkles', 'AI'],
        ]],
        [__('Hosting'), [
            ['sites.index', 'globe', __('Sites')],
            ['laravel.index', 'layers', 'Laravel'],
            ['dns.index', 'network', __('Domains & DNS')],
            ['mail.index', 'mail', __('Email')],
            ['databases.index', 'database', __('Databases')],
            ['ssl.index', 'shield-check', __('SSL Certificates')],
        ]],
        [__('Accounts'), [
            ['customers.index', 'users', __('Customers & Plans')],
        ]],
        [__('Server'), [
            ['security.index', 'shield-alert', __('Security')],
            ['backups.index', 'archive', __('Backups')],
            ['services.index', 'server-cog', __('Services')],
            ['components.index', 'package-plus', __('Software')],
            ['settings.general', 'settings', __('Settings')],
        ]],
    ];
    $user = auth()->user();
    if ($user?->is_admin && ! $user->isFullAdmin()) {
        // 设置仅供完全管理员使用；只读
        // 账户也不使用 AI。
        $nav[3][1] = array_values(array_filter($nav[3][1], fn ($i) => $i[0] !== 'settings.general'));
        if ($user->isReadOnly()) {
            $nav[0][1] = array_values(array_filter($nav[0][1], fn ($i) => $i[0] !== 'ai.index'));
        }
    }
    if ($user?->isCustomer()) {
        // 客户只能看到自己套餐内的托管资源。
        $nav = [
            [null, [['dashboard', 'layout-dashboard', __('Overview')], ['usage', 'chart-column', __('Usage')]]],
            [__('Hosting'), array_values(array_filter([
                ['sites.index', 'globe', __('Sites')],
                $user->allows('laravel') ? ['laravel.index', 'layers', 'Laravel'] : null,
                $user->allows('dns') ? ['dns.index', 'network', __('Domains & DNS')] : null,
                $user->allows('mail') ? ['mail.index', 'mail', __('Email')] : null,
                ['databases.index', 'database', __('Databases')],
                ['ssl.index', 'shield-check', __('SSL Certificates')],
                $user->allows('backups') ? ['backups.index', 'archive', __('Backups')] : null,
            ]))],
        ];
    } elseif ($user && ! $user->is_admin) {
        // Laravel 应用的成员只能看到自己的应用。
        $nav = [[__('Hosting'), [['laravel.index', 'layers', 'Laravel']]]];
    }
    // 显示在菜单项旁的问题计数。
    $alerts = match (true) {
        (bool) $user?->is_admin => [
            'monitor.index' => [(int) \Illuminate\Support\Facades\Cache::get(\App\Services\Monitor\LiveStats::ATTENTION_KEY, 0), __(':count site or attack needs your attention|:count sites or attacks need your attention')],
            'security.index' => [\App\Services\Security\Scans::attentionCount(), __(':count serious security finding needs your attention|:count serious security findings need your attention')],
            'ssl.index' => [\App\Models\Certificate::attentionCount(), __(':count certificate needs your attention|:count certificates need your attention')],
            'mail.index' => [\App\Models\MailDomain::where('status', \App\Enums\MailDomainStatus::Failed)->count(), __(':count mail domain needs your attention|:count mail domains need your attention')],
            'laravel.index' => [\App\Models\LaravelApp::attentionCount(), __(':count Laravel application needs your attention|:count Laravel applications need your attention')],
            'customers.index' => [app(\App\Services\Customers\Quotas::class)->attentionCount(), __(':count customer quota needs your attention|:count customer quotas need your attention')],
            'backups.index' => [count(app(\App\Services\Backups\Backups::class)->problems()), __(':count backup problem needs your attention|:count backup problems need your attention')],
            'services.index' => [count(\App\Services\System\SystemServices::problems()), __(':count stopped service needs your attention|:count stopped services need your attention')],
            'settings.general' => [count(app(\App\Services\Updates\Updates::class)->notices()), __(':count update notice needs your attention|:count update notices need your attention')],
        ],
        (bool) $user?->isCustomer() => [
            'ssl.index' => [\App\Models\Certificate::attentionCount($user), __(':count certificate needs your attention|:count certificates need your attention')],
        ],
        default => [],
    };
    $impersonator = \App\Support\Impersonation::administrator();
    $panelName = trim((string) \App\Models\Setting::get('panel.name', ''));
    $panelName = $panelName !== '' ? $panelName : 'cpx';
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="robots" content="noindex, nofollow">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>{{ __($title ?? 'Cpx') }}</title>
        <x-favicon />
        <script>
            try { const t = localStorage.getItem('cpx-theme'); if (t) document.documentElement.dataset.theme = t; } catch {}
        </script>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireStyles
    </head>
    <body class="min-h-screen" x-data="{ menu: false }">
        <div class="flex min-h-screen">
            {{-- 侧边栏 --}}
            <aside :class="menu ? 'translate-x-0' : '-translate-x-full'" class="fixed inset-y-0 left-0 z-40 flex w-60 -translate-x-full flex-col border-r border-nav-line bg-nav text-nav-fg transition-transform lg:sticky lg:top-0 lg:h-screen lg:shrink-0 lg:translate-x-0">
                <div class="flex h-14 shrink-0 items-center px-4">
                    <a href="{{ route('dashboard') }}" wire:navigate class="flex items-center gap-2.5 rounded-md" aria-label="{{ __('Overview') }}">
                        <x-logo class="size-7" />
                        <span class="truncate text-[16.5px] font-semibold tracking-[-0.015em] text-nav-strong">{{ $panelName }}</span>
                    </a>
                </div>

                <nav class="flex-1 overflow-y-auto px-3 pt-1 pb-4 text-[13.5px]" aria-label="{{ __('Main menu') }}">
                    @foreach ($nav as [$group, $items])
                        <div class="mt-5 first:mt-1">
                            @if ($group)
                                <p class="mb-1 px-2.5 text-xs font-medium text-nav-muted">{{ __($group) }}</p>
                            @endif
                            <div class="space-y-px">
                                @foreach ($items as [$route, $icon, $label])
                                    @if ($route)
                                        @php $on = request()->routeIs($route) || request()->routeIs(\Illuminate\Support\Str::before($route, '.').'.*'); @endphp
                                        <a href="{{ route($route) }}" wire:navigate @if ($on) aria-current="page" @endif
                                           class="relative flex h-8 items-center gap-2.5 rounded-md px-2.5 {{ $on ? 'bg-nav-active font-medium text-nav-strong before:absolute before:inset-y-1.5 before:-left-3 before:w-[3px] before:rounded-r-full before:bg-accent' : 'hover:bg-nav-active hover:text-nav-strong' }}">
                                            {{-- 青色仅用于品牌和 AI。 --}}
                                            <x-icon :name="$icon" stroke-width="1.75" @class(['text-accent' => $icon === 'sparkles', 'text-nav-strong' => $on && $icon !== 'sparkles', 'text-nav-muted' => ! $on && $icon !== 'sparkles']) />{{ __($label) }}
                                            @if ($alerts[$route][0] ?? 0)
                                                <span class="num ml-auto rounded bg-warn/15 px-1.5 text-2xs leading-[18px] font-semibold text-warn" title="{{ trans_choice($alerts[$route][1], $alerts[$route][0]) }}">{{ $alerts[$route][0] }}</span>
                                            @endif
                                        </a>
                                    @else
                                        <span aria-disabled="true" title="{{ __('Coming in later versions') }}" class="flex h-8 cursor-not-allowed items-center gap-2.5 rounded-md px-2.5 text-nav-muted/70">
                                            <x-icon :name="$icon" stroke-width="1.75" />{{ __($label) }}
                                        </span>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </nav>

                @if ($user)
                    <div class="border-t border-nav-line p-3">
                        <div class="flex items-center gap-2.5 px-1.5 py-1">
                            <a href="{{ route('account.profile') }}" wire:navigate class="group flex min-w-0 items-center gap-2.5" title="{{ __('Account details') }}">
                                <div class="grid size-8 shrink-0 place-items-center rounded-full bg-nav-active text-xs font-semibold text-nav-strong">{{ \Illuminate\Support\Str::of($user->name)->explode(' ')->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->join('') }}</div>
                                <div class="min-w-0 leading-tight">
                                    <p class="truncate text-[13px] font-medium text-nav-strong group-hover:underline">{{ $user->name }}</p>
                                    <p class="truncate text-2xs text-nav-muted">{{ match (true) { $user->is_admin => $user->roleName(), $user->isCustomer() => __('Customer · :package', ['package' => $user->customer?->package?->name]), default => __('Laravel team') } }}</p>
                                </div>
                            </a>
                            <form method="POST" action="{{ route('logout') }}" class="ml-auto">
                                @csrf
                                <button type="submit" class="rounded-md p-1.5 text-nav-muted hover:bg-nav-active hover:text-nav-strong" aria-label="{{ __('Sign out') }}" title="{{ __('Sign out') }}"><x-icon name="log-out" stroke-width="1.75" /></button>
                            </form>
                        </div>
                        @if ($user->is_admin)
                            <p class="mt-2 px-1.5 font-mono text-2xs text-nav-muted">{{ __('Current version') }} v{{ ltrim((string) config('cpx.version'), 'vV') }}</p>
                        @endif
                    </div>
                @endif
            </aside>
            <div x-show="menu" x-cloak @click="menu = false" class="fixed inset-0 z-30 bg-black/40 lg:hidden"></div>

            {{-- 工作区 --}}
            <div class="flex min-w-0 flex-1 flex-col">
                <header class="sticky top-0 z-20 flex h-14 items-center gap-3 border-b border-line bg-surface/90 px-4 backdrop-blur lg:px-8">
                    <button type="button" @click="menu = true" class="-ml-1 rounded-md p-2 hover:bg-surface-2 lg:hidden" aria-label="{{ __('Open the menu') }}"><x-icon name="menu" class="size-5" /></button>
                    <span class="hidden h-9 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] sm:flex">
                        <span class="size-2 rounded-full bg-ok"></span>
                        <span class="font-mono">{{ \App\Models\Setting::get('server.hostname') ?: gethostname() }}</span>
                    </span>
                    @if ($user)
                        <livewire:quick-search />
                    @endif
                    <div class="ml-auto flex items-center gap-1">
                        @if ($user?->is_admin && ! $user->isReadOnly())
                            @if (request()->routeIs('ai.*'))
                                <a href="{{ route('ai.index') }}" wire:navigate class="flex h-9 items-center gap-2 rounded-md bg-accent-soft px-3 text-[13px] font-medium text-accent hover:bg-accent/15">
                                    <x-icon name="sparkles" /><span class="hidden md:inline">AI</span>
                                </a>
                            @else
                                <button type="button" x-on:click="$dispatch('ai-open')" class="flex h-9 items-center gap-2 rounded-md bg-accent-soft px-3 text-[13px] font-medium text-accent hover:bg-accent/15" aria-label="AI">
                                    <x-icon name="sparkles" /><span class="hidden md:inline">AI</span>
                                </button>
                            @endif
                        @endif
                        <button type="button" onclick="cpxToggleTheme()" class="rounded-md p-2 text-muted hover:bg-surface-2 hover:text-fg" aria-label="{{ __('Change the theme') }}" title="{{ __('Change the theme') }}">
                            <x-icon name="sun-moon" class="size-[18px]" />
                        </button>
                        @if ($user?->isFullAdmin())
                            <livewire:power-menu />
                        @endif
                    </div>
                </header>

                @if ($user?->isReadOnly())
                    <div class="flex items-center gap-3 border-b border-info/30 bg-info-soft px-4 py-2.5 text-[13px] lg:px-8">
                        <x-icon name="eye" class="text-info" />
                        <span>{{ __('You are viewing with a read-only account: you can see everything but cannot change anything.') }}</span>
                    </div>
                @endif
                @if ($impersonator)
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-warn/30 bg-warn-soft px-4 py-2.5 text-[13px] lg:px-8">
                        <x-icon name="user-check" class="text-warn" />
                        <span class="min-w-0 flex-1"><x-t text="You are viewing as :name. This is the panel the customer sees."><x-slot:name><b class="font-medium">{{ $user->customer?->displayName() ?? $user->name }}</b></x-slot:name></x-t></span>
                        <form method="POST" action="{{ route('impersonation.leave') }}">
                            @csrf
                            <button type="submit" class="flex h-8 items-center gap-1.5 rounded-md border border-line bg-surface px-3 font-medium hover:bg-surface-2"><x-icon name="undo-2" />{{ __('Return as :name', ['name' => $impersonator->name]) }}</button>
                        </form>
                    </div>
                @endif
                <main class="mx-auto w-full max-w-[1440px] flex-1 space-y-6 px-4 py-6 lg:px-8 lg:py-8">
                    {{ $slot }}
                </main>
            </div>
        </div>

        @if ($user?->is_admin && ! $user->isReadOnly() && ! request()->routeIs('ai.*'))
            <livewire:ai.ai-drawer />
        @endif
        <x-toasts />
        <x-connection-lost />
        @livewireScripts
    </body>
</html>
