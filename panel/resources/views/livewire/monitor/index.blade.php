@php
    use App\Livewire\Monitor\LiveMonitor;
    use App\Services\Monitor\Health;
    use App\Services\Monitor\IpBlocks;
    use App\Services\Monitor\ResourceLimits;
    use App\Support\Badge;
    use App\Support\Bytes;
    use App\Support\Load;
    use Illuminate\Support\Carbon;
    $field = 'h-9 w-full rounded-md border border-line bg-surface px-2.5 text-[13.5px] outline-none focus:border-accent';
    $tz = config('cpx.timezone');
    $hasDb = ($snap['databases'] ?? []) !== [];
    $blockedBy = function (string $ip) use ($blocks) {
        foreach ($blocks as $b) {
            if (IpBlocks::contains($b->address, $ip)) {
                return $b;
            }
        }

        return null;
    };
    $cpuTone = fn (float $v) => $v >= 100 ? 'bg-crit' : ($v >= Health::CPU_WARN ? 'bg-warn' : 'bg-ok');
@endphp
<div class="space-y-6">
    @if ($poll)
        <div wire:poll.{{ $poll }} hidden></div>
    @endif

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="flex items-center gap-3">
                <h1 class="text-[22px] font-semibold tracking-tight">{{ __('Live Monitor') }}</h1>
                @if ($long)
                    <x-status-badge :status="new Badge(__('Average'), 'muted')" />
                @elseif ($snap)
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-ok-soft px-2 py-0.5 text-2xs font-medium text-ok">
                        <i class="size-1.5 animate-pulse rounded-full bg-ok"></i>{{ __('Live') }}
                    </span>
                @endif
            </div>
            <p class="mt-1 text-[13px] text-muted">{{ __('See how much each site uses the server and whether it is under attack, and step in with one click if needed.') }}</p>
        </div>
        <label class="flex items-center gap-2 text-[13px] text-muted">
            {{ __('Range') }}
            <select wire:model.live="range" class="h-9 rounded-md border border-line bg-surface px-2.5 text-[13.5px] text-fg">
                @foreach (LiveMonitor::RANGES as $key => [$label])
                    <option value="{!! e($key) !!}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
    </div>

    @if ($error)
        <div class="relative flex items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-crit"></span>
            <x-icon name="triangle-alert" class="text-crit" />
            <p>{{ $error }}</p>
        </div>
    @endif

    @if ($actionError && ! $acting)
        <div class="relative flex items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-crit"></span>
            <x-icon name="triangle-alert" class="text-crit" />
            <p class="min-w-0 flex-1">{{ $actionError }}</p>
            <button type="button" wire:click="$set('actionError', null)" class="text-muted hover:text-fg" aria-label="{{ __('Turn off') }}"><x-icon name="x" /></button>
        </div>
    @endif

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
            @foreach (LiveMonitor::TABS as $key => $label)
                <button type="button" role="tab" wire:click="setTab('{{ $key }}')" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                        class="-mb-px flex h-12 items-center gap-2 border-b-2 whitespace-nowrap {{ $tab === $key ? 'border-accent font-medium text-fg' : 'border-transparent text-muted hover:text-fg' }}">
                    {{ $label }}
                    @if ($key === 'attacks' && $openCount > 0)
                        <span class="num min-w-5 rounded-full bg-crit px-1.5 text-center text-2xs leading-5 font-semibold text-white">{{ $openCount }}</span>
                    @endif
                </button>
            @endforeach
        </div>

        {{-- 站点 --}}
        @if ($tab === 'sites')
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <p class="text-[13px] text-muted">
                    {{ __(':ranges Sites with problems are on top. Click a site to step in.', ['ranges' => $long ? __(':ranges average.', ['ranges' => LiveMonitor::RANGES[$range][0]]) : __('Last 10 seconds.')]) }}
                </p>
                <label class="relative ml-auto w-full sm:w-60">
                    <span class="sr-only">{{ __('Search sites') }}</span>
                    <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
                    <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search sites') }}"
                           class="h-9 w-full rounded-md border border-transparent bg-surface-2 pr-3 pl-9 text-[13.5px] outline-none focus:border-accent focus:bg-surface">
                </label>
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[980px] text-[13.5px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Site') }}</th>
                            <th class="w-40 px-3 py-2.5 font-medium">CPU</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ __('Memory') }}</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ __('PHP workers') }}</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ __('Requests/s') }}</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ __('Disk I/O') }}</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ __('Database') }}</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ __('Mail/h') }}</th>
                            <th class="py-2.5 pr-5 pl-3 font-medium">{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($rows as $row)
                            @php $u = $row['u']; $php = $u['php']; @endphp
                            <tr wire:key="site-{{ $row['site']->id }}" wire:click="open({{ $row['site']->id }})" class="cursor-pointer hover:bg-surface-2/60">
                                <td class="py-3 pr-3 pl-5">
                                    <button type="button" class="text-left font-mono text-[13px] font-medium hover:text-accent">{{ $row['site']->domain }}</button>
                                    <span class="block font-mono text-2xs text-muted">{{ $u['user'] }}</span>
                                </td>
                                <td class="px-3 py-3">
                                    <div class="flex items-center gap-2.5">
                                        <span class="h-1.5 w-16 overflow-hidden rounded-full bg-surface-2"><span class="block h-full rounded-full {{ $cpuTone($u['cpu']) }}" style="width: {{ min(100, max($u['cpu'], 1)) }}%"></span></span>
                                        <span class="num">{{ Load::cpu($u['cpu']) }}</span>
                                    </div>
                                </td>
                                <td class="num px-3 py-3 text-right whitespace-nowrap {{ $u['memory'] >= Health::MEMORY_WARN ? 'text-warn' : '' }}">{{ $u['memory'] > 0 ? Bytes::format($u['memory']) : '—' }}</td>
                                <td class="num px-3 py-3 text-right whitespace-nowrap">
                                    @if ($php['known'])
                                        <span @class(['font-medium text-crit' => $php['max_reached'] || $php['queue'] > 0])>{{ Load::number($php['busy'], $long ? 1 : 0) }} / {{ $php['max'] }}</span>
                                        @if ($php['queue'] > 0)
                                            <span class="block text-2xs text-crit">{{ __(':queue request queued|:queue requests queued', ['queue' => $php['queue']]) }}</span>
                                        @endif
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                                <td class="num px-3 py-3 text-right">
                                    {{ Load::rate($u['requests']) }}
                                    @if ($u['server_errors'] > 0)
                                        <span class="block text-2xs {{ $u['server_errors'] >= Health::ERRORS_WARN ? 'text-crit' : 'text-muted' }}">{{ __(':server_errors 5xx', ['server_errors' => Load::rate($u['server_errors'])]) }}</span>
                                    @endif
                                </td>
                                <td class="num px-3 py-3 text-right whitespace-nowrap text-muted">{{ Load::io($u['io']) }}</td>
                                <td class="num px-3 py-3 text-right whitespace-nowrap">
                                    @if (! $hasDb)
                                        <span class="text-muted">—</span>
                                    @elseif ($u['db']['connections'] < 0.5)
                                        <span class="text-muted">0</span>
                                    @else
                                        {{ __(':connections connection|:connections connections', ['connections' => Load::number($u['db']['connections'])]) }}
                                        @if ($u['db']['active'] >= 0.5)
                                            <span class="block text-2xs text-muted">{{ __(':active query running|:active queries running', ['active' => Load::number($u['db']['active'])]) }}</span>
                                        @endif
                                        @if ($u['db']['longest'] >= Health::SLOW_QUERY)
                                            <span class="block text-2xs text-warn">{{ __('longest :longest s', ['longest' => $u['db']['longest']]) }}</span>
                                        @endif
                                    @endif
                                </td>
                                <td class="num px-3 py-3 text-right {{ $u['mail_per_hour'] >= Health::MAIL_WARN ? 'font-medium text-warn' : '' }}">{{ Load::number($u['mail_per_hour']) }}</td>
                                <td class="py-3 pr-5 pl-3">
                                    <div class="flex flex-wrap gap-1">
                                        @foreach ($row['badges'] as $badge)
                                            <x-status-badge :status="$badge" />
                                        @endforeach
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-5 py-12 text-center">
                                    @if ($error)
                                        <p class="text-muted">{{ __('The measurements come from the server agent; they appear here when the agent runs.') }}</p>
                                    @elseif ($search !== '')
                                        <p class="text-muted">{{ __('No sites match your search.') }}</p>
                                    @else
                                        <p class="font-medium">{{ __('No sites to monitor yet') }}</p>
                                        <p class="mt-1 text-[13px] text-muted">{{ __('When you create a site, its usage appears here.') }}</p>
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                        @if ($search === '')
                            @foreach ($accounts as $a)
                                <tr wire:key="account-{{ $a['user'] }}" class="bg-surface-2/40">
                                    <td class="py-3 pr-3 pl-5">
                                        <span class="font-mono text-[13px]">{{ $a['user'] }}</span>
                                        <span class="block text-2xs text-muted">{{ __('The account\'s processes outside its sites (:sites site)|The account\'s processes outside its sites (:sites sites)', ['sites' => count($a['sites'])]) }}</span>
                                    </td>
                                    <td class="num px-3 py-3">{{ Load::cpu($a['cpu']) }}</td>
                                    <td class="num px-3 py-3 text-right">{{ $a['memory'] > 0 ? Bytes::format($a['memory']) : '—' }}</td>
                                    <td class="px-3 py-3 text-right text-muted">—</td>
                                    <td class="px-3 py-3 text-right text-muted">—</td>
                                    <td class="num px-3 py-3 text-right text-muted">{{ Load::io($a['io']) }}</td>
                                    <td class="num px-3 py-3 text-right">{{ $hasDb ? __(':connections connection|:connections connections', ['connections' => Load::number($a['db']['connections'])]) : '—' }}</td>
                                    <td class="num px-3 py-3 text-right">{{ Load::number($a['mail_per_hour']) }}</td>
                                    <td class="py-3 pr-5 pl-3"></td>
                                </tr>
                            @endforeach
                        @endif
                    </tbody>
                </table>
            </div>
            @if ($snap)
                <p class="border-t border-line px-5 py-3 text-2xs text-muted">
                    {{ __('CPU is a percentage of one core; 100% means using one core fully. Memory is the physical memory the site\'s processes use.') }}
                    @if (! $hasDb)
                        {{ __('Database load is not measured because there is no database server on this server.') }}
                    @endif
                </p>
            @endif

        {{-- 攻击 --}}
        @elseif ($tab === 'attacks')
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <button type="button" wire:click="openBlock" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">
                    <x-icon name="ban" />{{ __('Block IP') }}
                </button>
                <p class="text-[13px] text-muted sm:ml-2">{{ __('Addresses that crossed one of the rules. The panel does not block on its own; if you allowed AI, it can block for at most 24 hours.') }}</p>
                @if ($openCount > 0)
                    <x-ask-ai :question="__('Live Monitor shows attacking addresses that are not blocked. Which are real attacks, and what should I do?')" class="ml-auto" />
                @endif
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[820px] text-[13.5px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('IP address') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Destination') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Rule') }}</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ __('Intensity') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Started') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Status') }}</th>
                            <th class="w-28 py-2.5 pr-5 pl-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($suspects as $s)
                            @php
                                $blocked = $blockedBy($s['ip']);
                                $target = $s['target'] !== '' ? ($sitesByDomain[$s['target']] ?? null) : null;
                                $perTen = in_array($s['kind'], ['mail', 'ssh'], true);
                            @endphp
                            <tr wire:key="suspect-{{ $s['ip'] }}-{{ $s['target'] }}-{{ $s['kind'] }}" class="hover:bg-surface-2/60">
                                <td class="py-3 pr-3 pl-5 font-mono text-[13px] font-medium"><a href="{{ route('security.blocks.address', $s['ip']) }}" wire:navigate class="hover:text-accent" title="{{ __('See the sites this address visited') }}">{{ $s['ip'] }}</a></td>
                                <td class="px-3 py-3 font-mono text-[13px]">
                                    @if ($target)
                                        <button type="button" wire:click="open({{ $target->id }})" class="hover:text-accent">{{ $s['target'] }}</button>
                                    @else
                                        <span class="font-sans text-muted">{{ $s['target'] !== '' ? $s['target'] : __('Server') }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-3">{{ implode(', ', $s['rules']) }}</td>
                                <td class="num px-3 py-3 text-right whitespace-nowrap">
                                    {{ Load::number(max($s['count'], $s['peak'])) }}<span class="text-muted">{{ $perTen ? ' / 10 dk' : ' / dk' }}</span>
                                </td>
                                <td class="num px-3 py-3 whitespace-nowrap text-muted">{{ \App\Support\When::time(Carbon::parse($s['since'])) }}</td>
                                <td class="px-3 py-3">
                                    @if ($blocked)
                                        <x-status-badge :status="new Badge(__('Blocked'), 'info')" :title="Load::remaining($blocked->expires_at)" />
                                    @elseif ($s['count'] > 0)
                                        <x-status-badge :status="new Badge(__('Running'), 'crit')" />
                                    @else
                                        <x-status-badge :status="new Badge(__('Stopped'), 'muted')" />
                                    @endif
                                </td>
                                <td class="py-3 pr-5 pl-3 text-right">
                                    @unless ($blocked)
                                        <button type="button" wire:click="openBlock(@js($s['ip']), {{ $target?->id ?? 'null' }}, @js($s['kind']), @js(implode(', ', $s['rules'])))"
                                                class="h-8 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2">{{ __('Block') }}</button>
                                    @endunless
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-5 py-10 text-center">
                                    <p class="font-medium">{{ __('No attacks right now') }}</p>
                                    <p class="mt-1 text-[13px] text-muted">{{ __('Addresses that cross one of the rules are listed here and stay for 10 more minutes after they go quiet.') }}</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('Rules: 300 requests a minute from one address, 20 tries a minute on a sign-in page, 60 missing pages a minute, or 10 failed mail or SSH sign-ins in 10 minutes.') }}</p>

            <p class="border-t border-line px-5 py-3 text-[13px] text-muted">
                <x-t text=":link right now. To lift blocks, block in bulk or manage allowed addresses, use Security → IP blocks."><x-slot:link><a href="{{ route('security.blocks') }}" wire:navigate class="text-accent hover:underline">{{ trans_choice(':count address blocked|:count addresses blocked', $blocks->count(), ['count' => \App\Support\Num::format($blocks->count())]) }}</a></x-slot:link></x-t>
            </p>

        {{-- 邮件队列 --}}
        @elseif ($tab === 'mail')
            @if ($mailError)
                <p class="px-5 py-10 text-center text-[13.5px] text-muted">{{ $mailError }}</p>
            @elseif (! ($mail['installed'] ?? false))
                <div class="px-5 py-10 text-center">
                    <p class="font-medium">{{ __('The mail server is not installed') }}</p>
                    <p class="mt-1 text-[13px] text-muted"><x-t text="To see the queue, first install the mail server :link."><x-slot:link><a href="{{ route('mail.settings') }}" wire:navigate class="text-accent hover:underline">{{ __('from Email settings') }}</a></x-slot:link></x-t></p>
                </div>
            @else
                <div class="flex flex-wrap items-center gap-x-5 gap-y-2 border-b border-line px-5 py-3 text-[13.5px]">
                    <span><span class="num font-semibold">{{ $mail['active'] }}</span> <span class="text-muted">{{ __('sending') }}</span></span>
                    <span><span class="num font-semibold {{ $mail['deferred'] > 0 ? 'text-warn' : '' }}">{{ $mail['deferred'] }}</span> <span class="text-muted">ertelendi</span></span>
                    <span><span class="num font-semibold">{{ $mail['hold'] }}</span> <span class="text-muted">{{ __('held') }}</span></span>
                    <button type="button" wire:click="flushQueue" @disabled($mail['deferred'] === 0) class="ml-auto flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2 disabled:opacity-40">
                        <x-icon name="refresh-cw" />{{ __('Retry the queue now') }}
                    </button>
                </div>
                <div class="relative overflow-x-auto">
                    <table class="w-full min-w-[820px] text-[13.5px]">
                        <thead>
                            <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                                <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Sender domain') }}</th>
                                <th class="px-3 py-2.5 text-right font-medium">{{ __('Sending') }}</th>
                                <th class="px-3 py-2.5 text-right font-medium">{{ __('Deferred') }}</th>
                                <th class="px-3 py-2.5 text-right font-medium">{{ __('Held') }}</th>
                                <th class="px-3 py-2.5 font-medium">{{ __('Oldest') }}</th>
                                <th class="px-3 py-2.5 font-medium">{{ __('Delivery problem') }}</th>
                                <th class="w-32 py-2.5 pr-5 pl-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @forelse ($mail['domains'] as $d)
                                <tr wire:key="queue-{{ $d['domain'] }}" class="hover:bg-surface-2/60">
                                    <td class="py-3 pr-3 pl-5 font-mono text-[13px] font-medium">{{ $d['domain'] !== '' ? $d['domain'] : __('Bounced messages') }}</td>
                                    <td class="num px-3 py-3 text-right">{{ $d['active'] }}</td>
                                    <td class="num px-3 py-3 text-right {{ $d['deferred'] > 0 ? 'text-warn' : '' }}">{{ $d['deferred'] }}</td>
                                    <td class="num px-3 py-3 text-right">{{ $d['hold'] }}</td>
                                    <td class="num px-3 py-3 whitespace-nowrap text-muted">{{ Carbon::parse($d['oldest'])->timezone($tz)->diffForHumans() }}</td>
                                    <td class="max-w-72 truncate px-3 py-3 font-mono text-[12.5px] text-muted" title="{{ $d['reason'] }}">{{ $d['reason'] !== '' ? $d['reason'] : '—' }}</td>
                                    <td class="py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                        @if ($d['deferred'] > 0)
                                            <button type="button" wire:click="hold(@js($d['domain']))" class="text-[13px] text-muted hover:text-fg" title="{{ __('Waiting messages of this domain are not sent until you release them') }}">{{ __('Hold') }}</button>
                                        @endif
                                        @if ($d['hold'] > 0)
                                            <button type="button" wire:click="release(@js($d['domain']))" class="ml-3 text-[13px] text-muted hover:text-fg">{{ __('Release') }}</button>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-5 py-10 text-center">
                                        <p class="font-medium">{{ __('The queue is empty') }}</p>
                                        <p class="mt-1 text-[13px] text-muted">{{ __('All messages were delivered.') }}</p>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('Postfix retries deferred messages at intervals. To stop a site sending spam, hold its domain\'s messages; held messages are not sent until you release them.') }}</p>
            @endif

        {{-- 系统 --}}
        @else
            @if ($snap)
                @php $srv = $snap['server']; @endphp
                <dl class="grid grid-cols-2 gap-x-6 gap-y-3 border-b border-line px-5 py-4 text-[13.5px] sm:grid-cols-4">
                    <div><dt class="text-2xs text-muted">{{ __('CPU') }}</dt><dd class="num mt-0.5 font-medium">{{ Load::cpu($srv['cpu']) }} <span class="font-normal text-muted">{{ __('· :cpus core|· :cpus cores', ['cpus' => $srv['cpus']]) }}</span></dd></div>
                    <div><dt class="text-2xs text-muted">{{ __('Memory') }}</dt><dd class="num mt-0.5 font-medium">{{ Bytes::format($srv['memory']) }} <span class="font-normal text-muted">/ {{ Bytes::format($srv['memory_total']) }}</span></dd></div>
                    <div><dt class="text-2xs text-muted">{{ __('Load average') }}</dt><dd class="num mt-0.5 font-medium">{{ implode('  ', array_map(fn ($l) => Load::number($l, 2), $srv['load'])) }}</dd></div>
                    <div><dt class="text-2xs text-muted">{{ __('Uptime') }}</dt><dd class="num mt-0.5 font-medium">{{ Load::uptime($srv['uptime']) }}</dd></div>
                </dl>
            @endif
            @if ($server)
                @php
                    $pts = $server['points'];
                    $sum = $server['summary'];
                    $fmtAt = fn ($at) => match ($span) { '24h' => \App\Support\When::time($at), '12m' => \App\Services\Stats\SiteStats::monthName($at), default => \App\Support\When::day($at) };
                    $labels = count($pts) > 1 ? [$fmtAt($pts[0]['at']), $fmtAt($pts[intdiv(count($pts), 2)]['at']), $fmtAt(end($pts)['at'])] : [];
                    $diskPts = array_map(fn ($p) => $p['disk_used'] ?? 0, $pts);
                @endphp
                <div class="border-b border-line px-5 py-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-[13.5px] font-medium">{{ __('Resource history') }}</p>
                        <div class="inline-flex rounded-md border border-line p-0.5 text-[13px]" role="group" aria-label="{{ __('History range') }}">
                            @foreach (\App\Services\Stats\ServerHistory::RANGES as $key => [$label])
                                <button type="button" wire:click="$set('span', '{{ $key }}')" aria-pressed="{{ $span === $key ? 'true' : 'false' }}"
                                        @class(['h-7 rounded px-2.5', 'bg-surface-2 font-medium text-fg' => $span === $key, 'text-muted hover:text-fg' => $span !== $key])>{{ $label }}</button>
                            @endforeach
                        </div>
                    </div>
                    @if (count($pts) < 2)
                        <p class="py-8 text-center text-[13px] text-muted">{{ __('There are not enough measurements for this range yet. Hourly values are added at the top of every hour.') }}</p>
                    @else
                        <div class="mt-4 grid gap-x-8 gap-y-5 sm:grid-cols-2">
                            <div>
                                <div class="flex items-baseline justify-between gap-3 text-[13px]"><span class="font-medium">{{ __('CPU') }}</span><span class="num text-muted">{{ __('avg. :cpu · peak :cpu_max', ['cpu' => Load::cpu($sum['cpu']), 'cpu_max' => Load::cpu($sum['cpu_max'])]) }}</span></div>
                                <x-line-chart :series="[array_column($pts, 'cpu')]" :max="100" :labels="$labels" class="mt-2" />
                            </div>
                            <div>
                                <div class="flex items-baseline justify-between gap-3 text-[13px]"><span class="font-medium">{{ __('Memory') }}</span><span class="num text-muted">{{ __('avg. :memory · peak :memory_max:memory_total', ['memory' => Bytes::format($sum['memory']), 'memory_max' => Bytes::format($sum['memory_max']), 'memory_total' => $sum['memory_total'] ? ' / '.Bytes::format($sum['memory_total']) : '']) }}</span></div>
                                <x-line-chart :series="[array_column($pts, 'memory')]" :max="$sum['memory_total'] ?: null" :labels="$labels" class="mt-2" />
                            </div>
                            <div>
                                <div class="flex items-baseline justify-between gap-3 text-[13px]"><span class="font-medium">{{ __('Disk') }}</span>
                                    <span @class(['num', 'text-muted' => ! $sum['disk_total'] || $sum['disk_used'] / $sum['disk_total'] < 0.9, 'font-medium text-warn' => $sum['disk_total'] && $sum['disk_used'] / $sum['disk_total'] >= 0.9])>
                                        {{ $sum['disk_used'] !== null ? Bytes::format($sum['disk_used']).($sum['disk_total'] ? ' / '.Bytes::format($sum['disk_total']).' ('.\App\Support\Num::percent(round($sum['disk_used'] / $sum['disk_total'] * 100)).')' : '') : __('Not measured') }}
                                    </span>
                                </div>
                                <x-line-chart :series="[$diskPts]" :max="$sum['disk_total'] ?: null" :labels="$labels" class="mt-2" />
                            </div>
                            <div>
                                <div class="flex items-baseline justify-between gap-3 text-[13px]"><span class="font-medium">{{ __('Network') }}</span><span class="num text-muted">{{ __('out :net_tx · in :net_rx', ['net_tx' => Bytes::format($sum['net_tx']), 'net_rx' => Bytes::format($sum['net_rx'])]) }}</span></div>
                                <x-line-chart :series="[array_column($pts, 'net_tx'), array_column($pts, 'net_rx')]" :labels="$labels" class="mt-2" />
                            </div>
                        </div>
                        <p class="mt-3 text-2xs text-muted">{{ __(':span In the network chart the solid line is outgoing and the dashed line incoming traffic. Hourly values are kept for 400 days.', ['span' => $span === '24h' ? __('15-minute averages.') : ($span === '7d' ? __('Hourly averages.') : ($span === '30d' ? __('4-hour averages.') : __('Daily averages.')))]) }}</p>
                    @endif
                </div>
            @endif
            @php
                $groups = collect($snap['services'] ?? [])->groupBy('group');
                $groupLabels = [
                    'cpx' => [__('Cpx\'s own services'), __('Services the panel needs to run; customer sites do not use them.')],
                    'shared' => [__('Shared services'), __('The web, PHP, database and mail servers all sites use together.')],
                    'system' => [__('Other system services'), __('The operating system\'s own services.')],
                ];
            @endphp
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[680px] text-[13.5px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Service') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Unit') }}</th>
                            <th class="px-3 py-2.5 text-right font-medium">CPU</th>
                            <th class="px-3 py-2.5 text-right font-medium">{{ __('Memory') }}</th>
                            <th class="py-2.5 pr-5 pl-3 text-right font-medium">{{ __('Disk I/O') }}</th>
                        </tr>
                    </thead>
                    @foreach ($groupLabels as $group => [$title, $hint])
                        @continue(! $groups->has($group))
                        <tbody class="divide-y divide-line border-b border-line">
                            <tr class="bg-surface-2/50">
                                <td colspan="5" class="px-5 py-2"><span class="font-medium">{{ $title }}</span> <span class="text-[13px] text-muted">· {{ $hint }}</span></td>
                            </tr>
                            @foreach ($groups[$group] as $svc)
                                <tr wire:key="svc-{{ $svc['unit'] }}" class="hover:bg-surface-2/60">
                                    <td class="py-2.5 pr-3 pl-5">{{ $svc['name'] }}</td>
                                    <td class="px-3 py-2.5 font-mono text-[12.5px] text-muted">{{ $svc['unit'] }}</td>
                                    <td class="num px-3 py-2.5 text-right">{{ Load::cpu($svc['cpu']) }}</td>
                                    <td class="num px-3 py-2.5 text-right">{{ $svc['memory'] > 0 ? Bytes::format($svc['memory']) : '—' }}</td>
                                    <td class="num py-2.5 pr-5 pl-3 text-right text-muted">{{ Load::io($svc['io']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                    @if ($groups->isEmpty())
                        <tbody><tr><td colspan="5" class="px-5 py-10 text-center text-[13px] text-muted">{{ $error ? __('The measurements come from the server agent.') : __('No measurements yet.') }}</td></tr></tbody>
                    @endif
                </table>
            </div>
        @endif
    </section>

    {{-- 站点对话框：站点使用的资源及干预措施。 --}}
    <x-modal :title="__('Step in on the site')" show="acting" size="max-w-2xl">
        @if ($site)
            <div class="flex h-12 items-center gap-3 border-b border-line px-5">
                <h2 class="min-w-0 truncate text-[14.5px] font-semibold"><x-t text="Step in for :domain"><x-slot:domain><span class="font-mono">{{ $site->domain }}</span></x-slot:domain></x-t></h2>
                @php
                    $health = $current ? \App\Services\Monitor\Health::site($current, count($siteAttackers), false)[0][0] : null;
                    $problem = $health?->label();
                    $question = $health && $health->tone() !== 'ok'
                        ? __('Live Monitor shows ":problem" on the :domain site. Find out why and tell me what I should do.', ['domain' => $site->domain, 'problem' => $problem])
                        : __('Is the current resource use of the :domain site normal? Is there anything I should watch out for?', ['domain' => $site->domain]);
                @endphp
                <x-ask-ai :question="$question" before="$wire.close();" class="ml-auto" />
                <a href="{{ route('sites.show', $site) }}" wire:navigate class="shrink-0 text-[13px] text-muted hover:text-fg">{{ __('Go to the site') }}</a>
                <button type="button" wire:click="close" class="text-muted hover:text-fg" aria-label="{{ __('Turn off') }}"><x-icon name="x" /></button>
            </div>
            <div class="max-h-[75vh] divide-y divide-line overflow-y-auto text-[13.5px]">
                @if ($actionError)
                    <p class="flex items-start gap-2 bg-crit-soft px-5 py-3 text-crit"><x-icon name="triangle-alert" class="mt-0.5 shrink-0" />{{ $actionError }}</p>
                @endif

                @if ($current)
                    <div class="grid gap-5 px-5 py-4 sm:grid-cols-2">
                        <div>
                            <div class="flex items-baseline justify-between"><span class="text-muted">CPU</span><span class="num font-medium">{{ Load::cpu($current['cpu']) }}</span></div>
                            <x-sparkline :points="array_column($history, 'cpu')" :max="100" class="mt-1 text-accent" />
                        </div>
                        <div>
                            <div class="flex items-baseline justify-between"><span class="text-muted">{{ __('Requests/s') }}</span><span class="num font-medium">{{ Load::rate($current['requests']) }}</span></div>
                            <x-sparkline :points="array_column($history, 'requests')" class="mt-1 text-accent" />
                        </div>
                        <dl class="grid grid-cols-3 gap-3 sm:col-span-2">
                            <div><dt class="text-2xs text-muted">{{ __('Memory') }}</dt><dd class="num font-medium">{{ $current['memory'] > 0 ? Bytes::format($current['memory']) : '—' }}</dd></div>
                            <div><dt class="text-2xs text-muted">{{ __('PHP workers') }}</dt><dd class="num font-medium {{ $current['php']['max_reached'] ? 'text-crit' : '' }}">{{ $current['php']['known'] ? Load::number($current['php']['busy']).' / '.$current['php']['max'] : '—' }}</dd></div>
                            <div><dt class="text-2xs text-muted">{{ __('Mail/h') }}</dt><dd class="num font-medium">{{ Load::number($current['mail_per_hour']) }}</dd></div>
                        </dl>
                        <p class="text-2xs text-muted sm:col-span-2">{{ __('Charts: :ranges; values are current.', ['ranges' => $long ? LiveMonitor::RANGES[$range][0] : __('last 10 minutes')]) }}</p>
                    </div>
                @else
                    <p class="px-5 py-4 text-muted">{{ __('No measurements for this site yet.') }}</p>
                @endif

                {{-- 攻击 --}}
                @if ($siteAttackers !== [])
                    <div class="px-5 py-4">
                        <p class="flex items-center gap-2 font-medium text-crit"><x-icon name="shield-alert" />{{ __(':site_attackers address is attacking this site|:site_attackers addresses are attacking this site', ['site_attackers' => count($siteAttackers)]) }}</p>
                        <ul class="mt-2 divide-y divide-line rounded-md border border-line">
                            @foreach ($siteAttackers as $a)
                                <li class="flex items-center gap-3 px-3 py-2">
                                    <span class="font-mono text-[13px]">{{ $a['ip'] }}</span>
                                    <span class="min-w-0 truncate text-muted">{{ implode(', ', $a['rules']) }}</span>
                                    <span class="num ml-auto shrink-0 text-muted">{{ __(':a / min', ['a' => Load::number($a['count'])]) }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <div class="mt-3 flex flex-wrap items-center gap-2">
                            <select wire:model="attackMinutes" aria-label="{{ __('Block duration') }}" class="h-9 rounded-md border border-line bg-surface px-2.5 text-[13.5px]">
                                @foreach (IpBlocks::DURATIONS as $m => $label)
                                    <option value="{{ $m }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <button type="button" wire:click="blockAttackers" wire:loading.attr="disabled" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">
                                <x-icon name="ban" />{{ __('Block all') }}
                            </button>
                        </div>
                    </div>
                @endif

                {{-- 最活跃地址 --}}
                @if (($current['top_ips'] ?? []) !== [])
                    <div class="px-5 py-4">
                        <h3 class="font-medium"><x-t text="Addresses sending the most requests :part"><x-slot:part><span class="font-normal text-muted">{{ __('· last 1 minute') }}</span></x-slot:part></x-t></h3>
                        <ul class="mt-2 divide-y divide-line rounded-md border border-line">
                            @foreach (array_slice($current['top_ips'], 0, 5) as $ip)
                                @php $blocked = $blockedBy($ip['ip']); @endphp
                                <li class="flex items-center gap-3 px-3 py-2">
                                    <span class="font-mono text-[13px]">{{ $ip['ip'] }}</span>
                                    <span class="num ml-auto text-muted">{{ __(':requests request|:requests requests', ['requests' => Load::number($ip['requests'])]) }}</span>
                                    @if ($blocked)
                                        <x-status-badge :status="new Badge(__('Blocked'), 'info')" />
                                    @else
                                        <button type="button" wire:click="openBlock(@js($ip['ip']), {{ $site->id }})" class="text-[13px] text-muted hover:text-fg">{{ __('Block') }}</button>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                {{-- 临时限制 --}}
                <form wire:submit="applyLimit" class="px-5 py-4">
                    <h3 class="font-medium">{{ __('Temporary resource limit') }}</h3>
                    @if ($currentLimit)
                        <div class="mt-2 flex flex-wrap items-center gap-3 rounded-md bg-info-soft px-3 py-2">
                            <span class="text-info">{{ __('Limited: :summary', ['summary' => $currentLimit->summary()]) }} · <span class="num">{{ Load::remaining($currentLimit->expires_at) }}</span></span>
                            <button type="button" wire:click="liftLimit({{ $currentLimit->id }})" class="ml-auto text-[13px] font-medium text-info hover:underline">{{ __('Remove limit') }}</button>
                        </div>
                    @else
                        <p class="mt-1 text-[13px] text-muted">{{ __('Slows the site down for a while; other sites are not affected. When the time is up, the limit lifts by itself.') }}</p>
                    @endif
                    <div class="mt-3 grid gap-3 sm:grid-cols-4">
                        <label class="block"><span class="mb-1 block text-2xs text-muted">CPU</span>
                            <select wire:model="limit.cpu" title="{{ __('100% is one whole core') }}" class="{{ $field }}">@foreach (LiveMonitor::CPU_CHOICES as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach</select>
                        </label>
                        <label class="block"><span class="mb-1 block text-2xs text-muted">{{ __('Memory') }}</span>
                            <select wire:model="limit.memory" class="{{ $field }}">@foreach (LiveMonitor::MEMORY_CHOICES as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach</select>
                        </label>
                        <label class="block"><span class="mb-1 block text-2xs text-muted">{{ __('PHP workers') }}</span>
                            <select wire:model="limit.php" class="{{ $field }}">@foreach (LiveMonitor::PHP_CHOICES as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach</select>
                        </label>
                        <label class="block"><span class="mb-1 block text-2xs text-muted">{{ __('Duration') }}</span>
                            <select wire:model="limit.minutes" class="{{ $field }}">@foreach (ResourceLimits::DURATIONS as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach</select>
                        </label>
                    </div>
                    <button type="submit" wire:loading.attr="disabled" wire:target="applyLimit" class="mt-3 h-9 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">
                        {{ $currentLimit ? __('Update limit') : __('Apply limit') }}
                    </button>
                </form>

                {{-- PHP 重启 --}}
                <div class="flex flex-wrap items-center gap-3 px-5 py-4">
                    <div class="min-w-0 flex-1">
                        <h3 class="font-medium">{{ __('Restart PHP') }}</h3>
                        <p class="mt-0.5 text-[13px] text-muted">{{ __('Cuts stuck requests. The site keeps answering with new PHP workers within a few seconds.') }}</p>
                    </div>
                    <button type="button" wire:click="restartPhp" wire:loading.attr="disabled" wire:target="restartPhp" class="flex h-9 items-center gap-2 rounded-md border border-line px-3.5 hover:bg-surface-2 disabled:opacity-40">
                        <x-icon name="rotate-cw" />{{ __('Restart') }}
                    </button>
                </div>
            </div>
        @endif
    </x-modal>

    {{-- 封禁 IP --}}
    <x-modal :title="__('Block IP')" show="blocking">
        <form wire:submit="saveBlock">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Block IP') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <div>
                    <label for="block-address" class="mb-1.5 block">{{ __('IP address or range') }}</label>
                    <input id="block-address" wire:model="block.address" required placeholder="{{ __('203.0.113.7 or 203.0.113.0/24') }}" autocomplete="off" spellcheck="false"
                           class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('block.address') ? 'border-crit' : 'border-line' }}">
                    @error('block.address')
                        <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                    @else
                        <p class="mt-1.5 text-2xs text-muted">{{ __('Your own address and the server\'s addresses cannot be blocked. A range can be /16 at most (/48 for IPv6).') }}</p>
                    @enderror
                </div>
                <div>
                    <label for="block-minutes" class="mb-1.5 block">{{ __('Duration') }}</label>
                    <select id="block-minutes" wire:model="block.minutes" class="{{ $field }}">
                        @foreach (IpBlocks::DURATIONS as $m => $label)
                            <option value="{{ $m }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="block-reason" class="mb-1.5 block"><x-t text="Reason :part"><x-slot:part><span class="text-muted">{{ __('(optional)') }}</span></x-slot:part></x-t></label>
                    <input id="block-reason" wire:model="block.reason" maxlength="200" class="{{ $field }}">
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('blocking', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="saveBlock" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Block') }}</button>
            </div>
        </form>
    </x-modal>
</div>
