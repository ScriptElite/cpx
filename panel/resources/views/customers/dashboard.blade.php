@php
    use App\Services\Customers\Quotas;
    use App\Support\Bytes;
    use App\Support\Num;

    $user = auth()->user();
    $worst = Quotas::worst($report);
    $sslAttention = \App\Models\Certificate::attentionCount($user);
    $securityAttention = $user->allows('security') ? \App\Services\Security\Scans::attentionCount($user) : 0;
    $securitySite = $securityAttention ? \App\Models\SecurityFinding::open()->visibleTo($user)->whereIn('severity', ['critical', 'high'])->value('site_id') : null;

    // 某行的条形宽度；限额为无限时为空。
    $pct = fn (array $row) => $row['ratio'] === null ? null : min(100, (int) round($row['ratio'] * 100));
    $tracks = ['ok' => 'bg-accent-soft', 'warn' => 'bg-warn-soft', 'crit' => 'bg-crit-soft'];
    $fills = ['ok' => 'bg-accent', 'warn' => 'bg-warn', 'crit' => 'bg-crit'];
    $values = ['ok' => 'text-fg', 'warn' => 'text-warn', 'crit' => 'text-crit'];

    // 用量横条，按客户通常关心的顺序。
    $quotaKeys = ['disk', 'traffic', 'databases', 'sites', 'subdomains'];

    // 四张概览卡片；套餐不包含的项目会被省略。
    $cards = array_values(array_filter([
        ['sites.index', 'globe', 'accent', $report['sites']['used'], __('Sites')],
        $user->allows('mail') ? ['mail.index', 'mail', 'info', $report['mailboxes']['used'], __('Mailboxes')] : null,
        $user->allows('laravel') ? ['laravel.index', 'layers', 'ok', $report['laravel_apps']['used'], 'Laravel'] : null,
        ['databases.index', 'database', 'warn', $report['databases']['used'], __('Databases')],
    ]));
    $tones = [
        'accent' => 'bg-accent-soft text-accent',
        'info' => 'bg-info-soft text-info',
        'ok' => 'bg-ok-soft text-ok',
        'warn' => 'bg-warn-soft text-warn',
    ];

    $actions = array_values(array_filter([
        ['sites.index', 'plus', __('Add site')],
        $user->allows('backups') ? ['backups.index', 'archive', __('Backups')] : null,
        ['ssl.index', 'shield-check', __('SSL certificates')],
        $user->allows('dns') ? ['dns.index', 'network', __('Domains & DNS')] : null,
        $user->allows('mail') ? ['mail.index', 'mail', __('Email')] : null,
        ['databases.index', 'database', __('Databases')],
    ]));

    // 复制按钮：把连接信息一键带走。
    $copyIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-3.5"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M15 5H6a1 1 0 0 0-1 1v9"/></svg>';
    $checkIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-3.5"><path d="M20 6 9 17l-5-5"/></svg>';
    $copy = fn (string $value) => '<button type="button" x-data="{ done: false }" @click="navigator.clipboard.writeText('.e(json_encode($value)).'); done = true; setTimeout(() => done = false, 1500)" class="grid size-7 shrink-0 place-items-center rounded-md text-muted hover:bg-surface-2 hover:text-fg" title="'.e(__('Copy')).'"><span x-show="!done">'.$copyIcon.'</span><span x-show="done" x-cloak class="text-accent">'.$checkIcon.'</span></button>';

    // 连接信息：邮箱、数据库、DNS、PHP。没有配置的项显示“未设置”。
    $none = __('Not set');
    $dbHost = $server['db_host'] !== '' ? $server['db_host'] : null;
@endphp

<x-layouts.app :title="__('Overview · Cpx')">
<div class="space-y-6">
    {{-- 问候与服务器概况 --}}
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="min-w-0">
            <h1 class="text-[22px] font-semibold tracking-tight">{{ __(':greeting, :name', ['greeting' => $greeting, 'name' => $user->name]) }}</h1>
            <p class="num mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-[13px] text-muted">
                <span class="inline-flex items-center gap-1.5">
                    <i class="size-1.5 rounded-full bg-ok"></i><span class="font-mono text-fg">{{ $server['hostname'] ?: '—' }}</span>
                </span>
                @if ($server['os'])
                    <span aria-hidden="true">·</span><span class="inline-flex items-center gap-1.5"><x-os-icon :os="$server['os']" />{{ $server['os'] }}</span>
                @endif
                @if ($server['cpus'])
                    <span aria-hidden="true">·</span><span>{{ trans_choice(':count core|:count cores', $server['cpus']) }}, {{ Bytes::format((int) $server['memory']) }}</span>
                @endif
                @if ($server['uptime_text'])
                    <span aria-hidden="true">·</span><span>{{ __('up :uptime', ['uptime' => $server['uptime_text']]) }}</span>
                @endif
            </p>
        </div>
        @unless ($user->isReadOnly())
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('account.profile') }}" wire:navigate class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2"><x-icon name="user-round" class="text-muted" />{{ __('Account') }}</a>
                <a href="{{ route('usage') }}" wire:navigate class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2"><x-icon name="chart-column" class="text-muted" />{{ __('Usage report') }}</a>
                <a href="{{ route('sites.index') }}" wire:navigate class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110"><x-icon name="plus" />{{ __('Add site') }}</a>
            </div>
        @endunless
    </div>

    @if ($worst !== 'ok')
        <div class="relative flex items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span @class(['absolute inset-y-0 left-0 w-1', 'bg-warn' => $worst === 'warn', 'bg-crit' => $worst === 'crit'])></span>
            <x-icon name="triangle-alert" @class(['text-warn' => $worst === 'warn', 'text-crit' => $worst === 'crit']) />
            <p class="min-w-0 flex-1">
                @if ($worst === 'crit')
                    {{ __('A limit of your plan is full. You cannot create new sites, mailboxes or applications; existing ones keep working. Free up space, or write to your hosting provider to upgrade your plan.') }}
                @else
                    {{ __('You are close to a limit of your plan.') }}
                @endif
            </p>
        </div>
    @endif

    @if ($securityAttention)
        <a href="{{ route('sites.scan', $securitySite) }}" wire:navigate class="flex items-center gap-3 rounded-xl border border-crit/30 bg-crit-soft px-5 py-3 text-[13.5px] text-crit hover:brightness-110">
            <x-icon name="shield-alert" />
            <span class="min-w-0 flex-1">{{ trans_choice('There is :count serious security finding|There are :count serious security findings', $securityAttention) }}</span>
            <x-icon name="chevron-right" />
        </a>
    @endif

    {{-- 资源用量与服务状态 --}}
    <section aria-labelledby="usage-title" class="space-y-3">
        <div class="flex items-center gap-3">
            <h2 id="usage-title" class="text-[14.5px] font-semibold">{{ __('Resource usage') }}</h2>
            <span class="hidden text-2xs text-muted sm:inline">{{ __('Live · limits come from your plan') }}</span>
            <a href="{{ route('usage') }}" wire:navigate class="ml-auto text-[13px] text-accent hover:underline">{{ __('Usage report') }}</a>
        </div>

        <div class="grid grid-cols-1 items-stretch gap-3 lg:grid-cols-[minmax(0,1.12fr)_minmax(0,1fr)]">
            {{-- 套餐用量横条 --}}
            <div class="overflow-hidden rounded-xl border border-line bg-surface">
                @foreach ($quotaKeys as $key)
                    @php $row = $report[$key]; $p = $pct($row); @endphp
                    <div @class(['grid grid-cols-[84px_minmax(0,1fr)_auto] items-center gap-3.5 px-[18px] py-[13px]', 'border-t border-line' => ! $loop->first])>
                        <span class="truncate text-[13.5px] font-medium">{{ $row['label'] }}</span>
                        <div @class(['h-2 overflow-hidden rounded-full', $tracks[$row['level']]]) role="progressbar" aria-valuenow="{{ $p ?? 0 }}" aria-valuemin="0" aria-valuemax="100" aria-label="{{ $row['label'] }}">
                            @if ($p !== null)
                                <span @class(['block h-full rounded-full transition-[width] duration-700', $fills[$row['level']]]) style="width: {{ max($p, $row['used'] > 0 ? 2 : 0) }}%"></span>
                            @endif
                        </div>
                        <span class="num text-[12.5px] whitespace-nowrap text-muted"><b @class(['font-semibold', $values[$row['level']]])>{{ $p !== null ? Num::percent($p) : '—' }}</b> · {{ $row['text'] }}</span>
                    </div>
                @endforeach
            </div>

            {{-- 当前服务状态：每项的在线/离线 --}}
            <div class="flex flex-col overflow-hidden rounded-xl border border-line bg-surface" aria-label="{{ __('Service status') }}">
                <div class="flex items-center gap-2 border-b border-line px-4 py-3">
                    <h3 class="text-[13.5px] font-semibold">{{ __('Service status') }}</h3>
                    <span class="ml-auto flex items-center gap-1.5 text-[11px] text-muted"><i class="size-1.5 rounded-full bg-ok"></i>{{ __('Live') }}</span>
                </div>
                @if ($services)
                    <div class="grid flex-1 grid-cols-2 gap-x-5 px-4 py-1">
                        @foreach ($services as $service)
                            <div class="flex min-w-0 items-center justify-between gap-2 border-b border-dashed border-line py-1.5 text-[12.5px] last:border-0" title="{{ $service['name'] }}">
                                <span class="min-w-0 truncate">{{ $service['name'] }}</span>
                                <span class="flex shrink-0 items-center gap-1.5">
                                    <i @class(['size-1.5 rounded-full', $service['online'] ? 'bg-ok' : 'bg-crit'])></i>
                                    <span class="text-[11px] text-muted">{{ $service['online'] ? __('Online') : __('Offline') }}</span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="grid flex-1 place-items-center px-4 py-8 text-center text-[13px] text-muted">
                        {{ __('The server agent cannot be reached') }}
                    </div>
                @endif
            </div>
        </div>
    </section>

    {{-- 概览卡片：站点、邮箱、Laravel 应用、数据库 --}}
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        @foreach ($cards as [$route, $icon, $tone, $count, $label])
            <a href="{{ route($route) }}" wire:navigate class="flex items-center gap-3.5 rounded-xl border border-line bg-surface px-5 py-4 hover:bg-surface-2/60">
                <span @class(['grid size-10 shrink-0 place-items-center rounded-lg', $tones[$tone]])><x-icon :name="$icon" class="size-5" /></span>
                <span class="min-w-0">
                    <span class="num block text-[22px] leading-none font-semibold tracking-tight">{{ $count }}</span>
                    <span class="mt-1 block truncate text-xs font-medium text-muted">{{ $label }}</span>
                </span>
            </a>
        @endforeach
    </div>

    {{-- 站点 --}}
    <section class="overflow-hidden rounded-xl border border-line bg-surface">
        <div class="flex items-center gap-3 border-b border-line px-5 py-3.5">
            <h2 class="text-[14.5px] font-semibold">{{ __('Sites') }}</h2>
            @if ($sslAttention)
                <span class="rounded bg-warn/15 px-1.5 text-2xs font-semibold text-warn" title="{{ trans_choice(':count certificate needs your attention|:count certificates need your attention', $sslAttention) }}">{{ $sslAttention }}</span>
            @endif
            <a href="{{ route('sites.index') }}" wire:navigate class="ml-auto text-[13px] text-accent hover:underline">{{ __('All sites') }}</a>
        </div>

        @if ($sites->isEmpty())
            <div class="px-5 py-10 text-center text-[13px] text-muted">
                <x-icon name="globe" class="mx-auto mb-2 text-muted" style="width: 36px; height: 36px; opacity: .6" />
                <p>{{ __('No sites yet. Add your first site to get started.') }}</p>
                @unless ($user->isReadOnly())
                    <a href="{{ route('sites.index') }}" wire:navigate class="mt-2 inline-block font-medium text-accent hover:underline">{{ __('Add site') }}</a>
                @endunless
            </div>
        @else
            <ul class="divide-y divide-line">
                @foreach ($sites as $site)
                    @php
                        $cert = $site->certificate;
                        $ssl = $cert === null ? 'none' : ($cert->isExpired() ? 'crit' : 'ok');
                    @endphp
                    <li>
                        <a href="{{ route('sites.show', $site) }}" wire:navigate class="flex items-center gap-3.5 px-5 py-4 hover:bg-surface-2/60">
                            <span class="grid size-11 shrink-0 place-items-center rounded-lg bg-accent-soft text-base font-semibold text-accent">{{ mb_substr($site->domain, 0, 1) }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-mono text-[14px] font-medium">{{ $site->domain }}</span>
                                <span class="mt-1 flex flex-wrap items-center gap-2 text-2xs">
                                    <span class="rounded-full bg-surface-2 px-2 py-0.5 font-medium text-muted">{{ $site->stackLabel() }}</span>
                                    <span @class([
                                        'rounded-full px-2 py-0.5 font-medium',
                                        'bg-ok-soft text-ok' => $ssl === 'ok',
                                        'bg-crit-soft text-crit' => $ssl === 'crit',
                                        'bg-surface-2 text-muted' => $ssl === 'none',
                                    ])>{{ $ssl === 'none' ? __('No SSL') : ($ssl === 'crit' ? __('SSL expired') : 'SSL') }}</span>
                                </span>
                            </span>
                            <x-icon name="chevron-right" class="shrink-0 text-muted" />
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    {{-- 快速入口 --}}
    <section aria-labelledby="actions-title" class="space-y-3">
        <div class="flex items-center gap-3">
            <h2 id="actions-title" class="text-[14.5px] font-semibold">{{ __('Quick actions') }}</h2>
            <span class="hidden text-2xs text-muted sm:inline">{{ __('Common hosting tasks') }}</span>
        </div>
        <div class="grid grid-cols-3 gap-px overflow-hidden rounded-xl border border-line bg-line">
            @foreach ($actions as [$route, $icon, $label])
                <a href="{{ route($route) }}" wire:navigate class="flex flex-col items-center justify-center gap-2 bg-surface px-2 py-4 text-[13px] text-fg hover:bg-surface-2">
                    <x-icon :name="$icon" class="size-5 text-muted" />
                    <span class="max-w-full truncate">{{ $label }}</span>
                </a>
            @endforeach
        </div>
    </section>

    {{-- 连接信息 --}}
    <section aria-labelledby="connections-title" class="space-y-3">
        <div class="flex flex-wrap items-center gap-3">
            <h2 id="connections-title" class="text-[14.5px] font-semibold">{{ __('Connection details') }}</h2>
            <span class="text-2xs text-muted">{{ __('All services use your hosting username') }} <span class="font-mono text-fg">{{ $sites->first()?->systemUser?->name ?? $user->name }}</span></span>
        </div>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            {{-- 邮箱 --}}
            <div class="flex flex-col overflow-hidden rounded-xl border border-line bg-surface">
                <div class="flex items-center gap-2 border-b border-line px-4 py-3 text-[13.5px] font-medium"><x-icon name="mail" class="text-accent" />{{ __('Email') }}</div>
                <div class="flex-1 px-4 py-1">
                    <div class="flex items-start justify-between gap-2 py-2">
                        <div class="min-w-0"><div class="text-[11.5px] text-muted">{{ __('Mail server') }}</div><div class="mt-0.5 font-mono text-[12.5px] break-all">{{ $server['mail_host'] ?: $none }}</div></div>
                        @if ($server['mail_host']){!! $copy($server['mail_host']) !!}@endif
                    </div>
                </div>
                <div class="flex flex-wrap gap-1.5 border-t border-line bg-surface-2/50 px-3.5 py-2">
                    <span class="rounded border border-line px-1.5 py-0.5 font-mono text-[10.5px] text-muted">SMTP 465</span>
                    <span class="rounded border border-line px-1.5 py-0.5 font-mono text-[10.5px] text-muted">587</span>
                    <span class="rounded border border-line px-1.5 py-0.5 font-mono text-[10.5px] text-muted">IMAP 993</span>
                    <span class="rounded border border-line px-1.5 py-0.5 font-mono text-[10.5px] text-muted">POP3 995</span>
                </div>
            </div>

            {{-- 数据库 --}}
            <div class="flex flex-col overflow-hidden rounded-xl border border-line bg-surface">
                <div class="flex items-center gap-2 border-b border-line px-4 py-3 text-[13.5px] font-medium"><x-icon name="database" class="text-accent" />{{ __('Databases') }}</div>
                <div class="flex-1 px-4 py-1">
                    @foreach ([['MySQL', '3306'], ['PostgreSQL', '5432']] as [$name, $port])
                        <div @class(['flex items-start justify-between gap-2 py-2', 'border-t border-dashed border-line' => ! $loop->first])>
                            <div class="min-w-0"><div class="text-[11.5px] text-muted">{{ $name }}</div><div class="mt-0.5 font-mono text-[12.5px] break-all">{{ $dbHost ?: $none }}</div></div>
                            @if ($dbHost){!! $copy($dbHost) !!}@endif
                        </div>
                    @endforeach
                </div>
                <div class="flex flex-wrap gap-1.5 border-t border-line bg-surface-2/50 px-3.5 py-2">
                    <span class="rounded border border-line px-1.5 py-0.5 font-mono text-[10.5px] text-muted">MySQL 3306</span>
                    <span class="rounded border border-line px-1.5 py-0.5 font-mono text-[10.5px] text-muted">PostgreSQL 5432</span>
                </div>
            </div>

            {{-- DNS --}}
            <div class="flex flex-col overflow-hidden rounded-xl border border-line bg-surface">
                <div class="flex items-center gap-2 border-b border-line px-4 py-3 text-[13.5px] font-medium"><x-icon name="network" class="text-accent" />{{ __('DNS servers') }}</div>
                <div class="flex-1 px-4 py-1">
                    @forelse ($server['nameservers'] as $ns)
                        <div @class(['flex items-start justify-between gap-2 py-2', 'border-t border-dashed border-line' => ! $loop->first])>
                            <div class="min-w-0"><div class="text-[11.5px] text-muted">{{ $loop->first ? __('Primary DNS') : __('Secondary DNS') }}</div><div class="mt-0.5 font-mono text-[12.5px] break-all">{{ $ns }}</div></div>
                            {!! $copy($ns) !!}
                        </div>
                    @empty
                        <div class="py-3 text-[12.5px] text-muted">{{ $none }}</div>
                    @endforelse
                </div>
                <div class="flex flex-wrap gap-1.5 border-t border-line bg-surface-2/50 px-3.5 py-2">
                    <span class="rounded border border-line px-1.5 py-0.5 font-mono text-[10.5px] text-muted">DNS 53</span>
                </div>
            </div>

            {{-- PHP 版本 --}}
            <div class="flex flex-col overflow-hidden rounded-xl border border-line bg-surface">
                <div class="flex items-center gap-2 border-b border-line px-4 py-3 text-[13.5px] font-medium"><x-icon name="terminal" class="text-accent" />{{ __('PHP versions') }}</div>
                <div class="flex-1 px-4 py-1">
                    @forelse ($phpVersions as $php)
                        <div @class(['flex items-start justify-between gap-2 py-2', 'border-t border-dashed border-line' => ! $loop->first])>
                            <div class="min-w-0">
                                <div class="text-[11.5px] text-muted">{{ __('Installed') }}</div>
                                <div class="mt-0.5 font-mono text-[12.5px]">{{ $php['name'] }}</div>
                            </div>
                            <span class="num shrink-0 pt-1 text-[11.5px] text-muted">{{ Bytes::format((int) $php['memory']) }}</span>
                        </div>
                    @empty
                        <div class="py-3 text-[12.5px] text-muted">{{ __('None') }}</div>
                    @endforelse
                </div>
                <div class="flex flex-wrap gap-1.5 border-t border-line bg-surface-2/50 px-3.5 py-2">
                    @forelse ($phpVersions as $php)
                        <span class="rounded border border-line px-1.5 py-0.5 font-mono text-[10.5px] text-muted">{{ $php['name'] }}</span>
                    @empty
                        <span class="text-[10.5px] text-muted">{{ __('None') }}</span>
                    @endforelse
                </div>
            </div>
        </div>
    </section>
</div>
</x-layouts.app>
