@php
    use App\Models\SecurityFinding;
    use App\Services\Monitor\IpBlocks;
    use App\Services\Security\Fail2ban;
    use App\Services\Security\Firewall;
    use App\Services\Security\Ssh;
    use App\Services\Security\TwoFactor;
    use App\Services\Security\Waf;
    use App\Support\Badge;
    $tz = config('cpx.timezone');
    $field = 'h-9 rounded-md border bg-surface px-3 text-[13.5px] outline-none focus:border-accent';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $link = 'text-[13px] text-accent hover:underline whitespace-nowrap';
    $when = fn ($t) => \App\Support\When::withTime($t);
    $row = 'grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6';
@endphp
<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-[22px] font-semibold tracking-tight">{{ __('Security') }}</h1>
            <p class="mt-1 max-w-3xl text-[13px] text-muted">{{ __('Which ports the server answers on, the firewall against web attacks, the scan for malicious files on the sites, and how people sign in to the panel and SSH.') }}</p>
        </div>
        <a href="{{ route('security.blocks') }}" wire:navigate class="{{ $btn }}">
            <x-icon name="ban" />{{ __('IP blocks') }}
            <span class="num rounded-full bg-surface-2 px-1.5 text-2xs leading-5 font-medium text-muted">{{ \App\Support\Num::format($blockCount) }}</span>
        </a>
    </div>

    @if ($refused)
        <div class="flex items-start gap-3 rounded-xl border border-line bg-warn-soft px-5 py-3 text-[13.5px]" role="alert">
            <x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />
            <p class="flex-1">{{ $refused }}</p>
            <button type="button" wire:click="$set('refused', null)" class="text-muted hover:text-fg" aria-label="{{ __('Turn off') }}"><x-icon name="x" /></button>
        </div>
    @endif

    @if ($sshPortChange)
        <div class="rounded-xl border border-line bg-warn-soft px-5 py-4 text-[13.5px]" role="alert">
            <p class="flex items-start gap-3">
                <x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />
                <span class="flex-1 space-y-1.5">
                    <span class="block"><x-t text="SSH is open on both port :from and port :to right now. Try connecting through the new port:"><x-slot:from><span class="num font-mono">{{ $sshPortChange['from'] }}</span></x-slot:from><x-slot:to><span class="num font-mono">{{ $sshPortChange['to'] }}</span></x-slot:to></x-t></span>
                    <code class="block w-fit max-w-full overflow-x-auto rounded-md border border-line bg-surface px-2.5 py-1 font-mono text-[13px]">ssh -p {{ $sshPortChange['to'] }} {{ $sshUser }}{{ '@' }}{{ request()->getHost() }}</code>
                    <span class="block text-muted">{{ __('If you could connect, close the old port. If you cannot, open the new port in the firewall in front of your server (in your provider\'s panel), or cancel. Your open SSH sessions are not closed; both ports stay open until you decide.') }}</span>
                </span>
            </p>
            <div class="mt-3 flex flex-wrap gap-2 pl-7">
                <button type="button" wire:click="acceptSshPort" wire:loading.attr="disabled" class="{{ $primary }}">{{ __('Connected, close port :from', ['from' => $sshPortChange['from']]) }}</button>
                <button type="button" wire:click="revertSshPort" wire:loading.attr="disabled" class="{{ $btn }}">{{ __('Cancel, stay on port :from', ['from' => $sshPortChange['from']]) }}</button>
            </div>
        </div>
    @endif

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
            @foreach ($this::TABS as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="$set('tab', @js($key))"
                        @class(['-mb-px h-12 border-b-2 whitespace-nowrap', 'border-accent font-medium text-fg' => $tab === $key, 'border-transparent text-muted hover:text-fg' => $tab !== $key])>
                    {{ $label }}
                </button>
            @endforeach
        </div>

        {{-- 防火墙 --}}
        @if ($tab === 'firewall')
            <div class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3 text-[13.5px]">
                @if ($firewall['enabled'])
                    <x-status-badge :status="$active ? new Badge(__('On'), 'ok') : new Badge(__('On, waiting to be applied'), 'warn')" />
                    <span class="text-muted">{{ __('Only the ports allowed below answer.') }}</span>
                    <button type="button" wire:click="setFirewall(false)" class="{{ $btn }} ml-auto">{{ __('Turn off') }}</button>
                @else
                    <x-status-badge :status="new Badge(__('Off'), 'muted')" />
                    <span class="text-muted">{{ __('All ports are open. When you turn it on, only allowed ports answer.') }}</span>
                    <button type="button" wire:click="$set('confirmingFirewall', true)" class="{{ $primary }} ml-auto"><x-icon name="shield" />{{ __('Open') }}</button>
                @endif
                <button type="button" wire:click="openRule(null)" class="{{ $btn }}"><x-icon name="plus" />{{ __('Add rule') }}</button>
            </div>
            @if ($agentError)
                <p class="border-b border-line bg-warn-soft px-5 py-2.5 text-[13px]">{{ $agentError }}</p>
            @endif
            <div class="relative overflow-x-auto">
                <table class="w-full text-[13.5px] sm:min-w-[720px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Rule') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Ports') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium md:table-cell">{{ __('From') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Action') }}</th>
                            <th class="py-2.5 pr-5 pl-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($services as $s)
                            <tr wire:key="svc-{{ $s['id'] }}" @class(['hover:bg-surface-2/60', 'text-muted' => ! $s['enabled']])>
                                <td class="py-3 pr-3 pl-5">
                                    <span class="font-medium">{{ $s['name'] }}</span>
                                    <span class="mt-0.5 block text-[12.5px] text-muted">{{ $s['help'] }}</span>
                                </td>
                                <td class="px-3 py-3 font-mono text-[13px]">{{ $s['ports'] }} <span class="text-muted">{{ $s['protocol'] === 'both' ? 'tcp/udp' : $s['protocol'] }}</span></td>
                                <td class="hidden px-3 py-3 md:table-cell">{{ $s['id'] === 'panel' ? __('Everyone; your address is never closed out') : __('Everyone') }}</td>
                                <td class="px-3 py-3">
                                    @if ($s['enabled'])
                                        <x-status-badge :status="new Badge(__('Allow'), 'ok')" />
                                    @else
                                        <x-status-badge :status="new Badge(__('Off'), 'muted')" />
                                    @endif
                                </td>
                                <td class="py-3 pr-5 pl-3 text-right">
                                    @if ($s['locked'])
                                        <span class="text-2xs text-muted" title="{{ __('The panel port cannot be closed') }}">{{ __('Locked') }}</span>
                                    @else
                                        <button type="button" wire:click="toggleService('{{ $s['id'] }}')" class="{{ $link }}">{{ $s['enabled'] ? __('Turn off') : __('Open') }}</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        @foreach ($firewall['rules'] as $r)
                            <tr wire:key="rule-{{ $r['id'] }}" class="hover:bg-surface-2/60">
                                <td class="py-3 pr-3 pl-5 font-medium">{{ $r['name'] }}</td>
                                <td class="px-3 py-3 font-mono text-[13px]">{{ $r['ports'] }} <span class="text-muted">{{ $r['protocol'] === 'both' ? 'tcp/udp' : $r['protocol'] }}</span></td>
                                <td class="hidden px-3 py-3 font-mono text-[13px] md:table-cell">{{ $r['sources'] ? implode(', ', array_slice($r['sources'], 0, 3)).(count($r['sources']) > 3 ? ' +'.(count($r['sources']) - 3) : '') : __('Everyone') }}</td>
                                <td class="px-3 py-3">
                                    <x-status-badge :status="$r['action'] === 'deny' ? new Badge(__('Block'), 'crit') : new Badge(__('Allow'), 'ok')" />
                                </td>
                                <td class="py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                    <button type="button" wire:click="openRule('{{ $r['id'] }}')" class="{{ $link }}">{{ __('Edit') }}</button>
                                    <button type="button" wire:click="deleteRule('{{ $r['id'] }}')" class="ml-3 text-[13px] text-crit hover:underline">{{ __('Delete') }}</button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($uncovered->isNotEmpty())
                <p class="border-t border-line px-5 py-3 text-[13px]">
                    <x-icon name="triangle-alert" class="mr-1 inline size-3.5 text-warn" />
                    {{ __('Services are running on these ports but no rule opens them:enabled:', ['enabled' => $firewall['enabled'] ? __('; they cannot be reached from outside') : __('; they close when the firewall turns on')]) }}
                    @foreach ($uncovered as $l)
                        <span class="font-mono">{{ $l['port'] }}/{{ $l['protocol'] }}</span>{{ $l['process'] ? ' ('.$l['process'].')' : '' }}{{ $loop->last ? '.' : ',' }}
                    @endforeach
                </p>
            @endif
            <p class="border-t border-line px-5 py-3 text-2xs text-muted">
                @if ($blockCount > 0)
                    <x-t :count="$blockCount" text="Your IP is :my_ip. Rules that would cut this IP off from the panel port (:panel_port) are not accepted, so you cannot lock yourself out. Blocked IPs are applied after this protection; :blocked IP is blocked.|Your IP is :my_ip. Rules that would cut this IP off from the panel port (:panel_port) are not accepted, so you cannot lock yourself out. Blocked IPs are applied after this protection; :blocked IPs are blocked." :with="['panel_port' => $panelPort]">
                        <x-slot:my_ip><span class="font-mono">{{ $myIp }}</span></x-slot:my_ip>
                        <x-slot:blocked><a href="{{ route('security.blocks') }}" wire:navigate class="text-accent hover:underline">{{ \App\Support\Num::format($blockCount) }}</a></x-slot:blocked>
                    </x-t>
                @else
                    <x-t text="Your IP is :my_ip. Rules that would cut this IP off from the panel port (:panel_port) are not accepted, so you cannot lock yourself out. Blocked IPs are applied after this protection; no IP is blocked yet." :with="['panel_port' => $panelPort]">
                        <x-slot:my_ip><span class="font-mono">{{ $myIp }}</span></x-slot:my_ip>
                    </x-t>
                @endif
            </p>

        {{-- WAF --}}
        @elseif ($tab === 'waf')
            @if (! $installed)
                <div class="px-5 py-12 text-center text-[13.5px]">
                    <p class="font-medium">{{ __('The web application firewall is not installed') }}</p>
                    <p class="mx-auto mt-1 max-w-lg text-muted">{{ __('ModSecurity and the OWASP Core Rule Set catch SQL injection, XSS and similar attacks on the sites. It runs in front of all sites using Nginx and Apache.') }}</p>
                    <a href="{{ route('components.index', ['tab' => 'other']) }}" wire:navigate class="{{ $primary }} mx-auto mt-4 w-fit"><x-icon name="package-plus" />{{ __('Install from Software') }}</a>
                </div>
            @else
                <div class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3 text-[13.5px]">
                    <span><x-t text="Server: :mode"><x-slot:mode><strong class="font-medium">{{ Waf::MODES[$server['mode']] }}</strong></x-slot:mode></x-t> <span class="text-muted">· {{ __('paranoia level :paranoia', ['paranoia' => $server['paranoia']]) }}{{ $ownModes ? __(' · :own_modes site in its own mode| · :own_modes sites in their own mode', ['own_modes' => $ownModes]) : '' }}</span></span>
                    <select wire:model.live="wafSite" class="{{ $field }} border-line ml-auto max-w-56" aria-label="{{ __('Site') }}">
                        <option value="0">{{ __('All sites') }}</option>
                        @foreach ($sites as $s)
                            <option value="{{ $s->id }}">{{ $s->domain }}</option>
                        @endforeach
                    </select>
                    <button type="button" wire:click="openWafSettings" class="{{ $btn }}"><x-icon name="settings-2" />{{ __('Settings') }}</button>
                </div>
                @if ($wafError)
                    <p class="px-5 py-10 text-center text-[13.5px] text-muted">{{ $wafError }}</p>
                @else
                    <div class="relative overflow-x-auto">
                        <table class="w-full text-[13.5px] sm:min-w-[860px]">
                            <thead>
                                <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                                    <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Time') }}</th>
                                    <th class="px-3 py-2.5 font-medium">{{ __('Address') }}</th>
                                    <th class="px-3 py-2.5 font-medium">{{ __('Requests') }}</th>
                                    <th class="hidden px-3 py-2.5 font-medium lg:table-cell">{{ __('Rule') }}</th>
                                    <th class="px-3 py-2.5 font-medium">{{ __('Result') }}</th>
                                    <th class="py-2.5 pr-5 pl-3"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-line">
                                @forelse ($events as $e)
                                    @php
                                        $hit = collect($e['rules'])->first();
                                        $time = \Illuminate\Support\Carbon::parse($e['time']);
                                        $path = parse_url((string) $e['uri'], PHP_URL_PATH) ?: '/';
                                    @endphp
                                    <tr wire:key="ev-{{ $e['id'] }}" class="align-top hover:bg-surface-2/60">
                                        <td class="num py-3 pr-3 pl-5 whitespace-nowrap text-muted">{{ $when($time) }}</td>
                                        <td class="px-3 py-3 font-mono text-[13px]">{{ $e['ip'] }}</td>
                                        <td class="max-w-[20rem] px-3 py-3">
                                            <span class="block truncate font-mono text-[13px]" title="{{ $e['method'] }} {{ $e['uri'] }}">{{ $e['method'] }} {{ $e['uri'] }}</span>
                                            <span class="block font-mono text-2xs text-muted">{{ $e['site']?->domain ?? $e['host'] }}</span>
                                        </td>
                                        <td class="hidden max-w-[18rem] px-3 py-3 lg:table-cell">
                                            @if ($hit)
                                                <span class="font-mono text-[13px]">{{ $hit['id'] }}</span>
                                                <span class="block truncate text-2xs text-muted" title="{{ $hit['message'] }}">{{ $hit['message'] }}</span>
                                            @endif
                                        </td>
                                        <td class="px-3 py-3 whitespace-nowrap">
                                            <x-status-badge :status="$e['blocked'] ? new Badge(__('Blocked'), 'crit') : new Badge(__('Logged'), 'warn')" />
                                            @if ($e['score'])
                                                <span class="num mt-0.5 block text-2xs text-muted">{{ __('score :score', ['score' => $e['score']]) }}</span>
                                            @endif
                                        </td>
                                        <td class="py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                            <div class="flex flex-col items-end gap-1">
                                            @if (in_array($e['ip'], $blocked, true))
                                                <span class="text-2xs text-muted">{{ __('Blocked') }}</span>
                                            @else
                                                <button type="button" wire:click="openBlock(@js($e['ip']), {{ $e['site']?->id ?? 'null' }}, @js('WAF: '.($hit ? $hit['id'].' '.$hit['message'] : $e['uri'])))" class="{{ $link }}">{{ __('Block IP') }}</button>
                                            @endif
                                            @if ($e['site'] && $hit)
                                                <a href="{{ route('sites.waf', ['site' => $e['site']->id, 'rule' => $hit['id'], 'path' => $path]) }}" wire:navigate class="{{ $link }}" title="{{ __('If this rule blocks the site\'s legitimate requests') }}">{{ __('Add exception') }}</a>
                                            @endif
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="px-5 py-12 text-center">
                                            <p class="font-medium">{{ __('No attacks caught') }}</p>
                                            <p class="mt-1 text-[13px] text-muted">{{ __('Requests the WAF logged or blocked appear here.') }}</p>
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('The newest 100 events. Each site\'s own mode and rule exceptions are on the site\'s page: Security → WAF.') }}</p>
                @endif
            @endif

        {{-- 扫描 --}}
        @elseif ($tab === 'scan')
            @if ($running)
                <div wire:poll.3s hidden></div>
            @endif
            <div class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3 text-[13.5px]">
                @if ($running)
                    <x-status-badge :status="new Badge(__('Scanning'), 'info', true)" />
                    <span class="num text-muted">{{ __(':sites_done / :sites_total sites · :files files', ['sites_done' => $running->sites_done, 'sites_total' => $running->sites_total, 'files' => \App\Support\Num::format($running->files, 0)]) }}</span>
                @elseif ($last)
                    <span class="text-muted">{{ __('Last scan :when', ['when' => $when($last->finished_at)]) }} · {{ $last->triggerLabel() }} · <x-t text=":files file|:files files" :count="$last->files"><x-slot:files><span class="num">{{ \App\Support\Num::format($last->files, 0) }}</span></x-slot:files></x-t>{{ $last->clamav ? __(' · with ClamAV') : '' }}</span>
                    @if ($last->status !== 'succeeded')
                        <x-status-badge :status="$last->status === 'failed' ? new Badge(__('Failed'), 'crit') : new Badge(__('Some sites could not be scanned'), 'warn')" title="{{ $last->error }}" />
                    @endif
                @else
                    <span class="text-muted">{{ __('No scan has run yet. The server is scanned every Sunday at 03:20.') }}</span>
                @endif
                <select wire:model.live="findingStatus" class="{{ $field }} border-line ml-auto" aria-label="{{ __('Status') }}">
                    <option value="open">{{ __('Open (:open)', ['open' => $statusCounts['open'] ?? 0]) }}</option>
                    <option value="fixed">{{ __('Fixed (:fixed)', ['fixed' => $statusCounts['fixed'] ?? 0]) }}</option>
                    <option value="ignored">{{ __('Ignored (:ignored)', ['ignored' => $statusCounts['ignored'] ?? 0]) }}</option>
                </select>
                <button type="button" wire:click="scanServer" @disabled($running) class="{{ $primary }}"><x-icon name="scan-search" />{{ __('Scan the server') }}</button>
            </div>
            @include('livewire.security.findings', ['findings' => $findings, 'showSite' => true])

        {{-- 登录安全 --}}
        @else
            <div class="max-w-4xl divide-y divide-line px-5 text-[13.5px]">
                <div class="{{ $row }}">
                    <span>{{ __('Panel sign-in') }}</span>
                    <div class="space-y-1.5">
                        <p>{{ __('After 5 failed tries on an account, sign-in is locked for a minute; an address can try wrong at most :value times in 10 minutes.', ['value' => 30]) }}</p>
                        @if ($fail2banInstalled)
                            <p>
                                <x-status-badge :status="($fail2ban['running'] ?? false) ? new Badge(__('Fail2ban is running'), 'ok') : new Badge(__('Fail2ban is not running'), 'warn')" />
                                <span class="ml-1 text-muted">{{ __('An address with 10 failed sign-ins in 15 minutes cannot reach the panel for an hour. SSH and email sign-ins are protected too.') }}</span>
                            </p>
                            <p class="text-muted"><x-t text="Right now :bans are blocked by Fail2ban."><x-slot:bans><a href="{{ route('security.blocks', ['source' => 'fail2ban']) }}" wire:navigate class="text-accent hover:underline">{{ __(':bans address|:bans addresses', ['bans' => $bans]) }}</a></x-slot:bans></x-t></p>
                        @else
                            <p class="text-muted"><x-t text="Fail2ban is not installed; if you install it, addresses making brute-force attacks on panel, SSH and email sign-ins are blocked automatically. :link"><x-slot:link><a href="{{ route('components.index', ['tab' => 'other']) }}" wire:navigate class="text-accent hover:underline">{{ __('Install from Software') }}</a></x-slot:link></x-t></p>
                        @endif
                    </div>
                </div>

                <form wire:submit="saveTwoFactor" class="{{ $row }}">
                    <label for="require2fa" class="sm:pt-2">{{ __('Two-step verification') }}</label>
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <select id="require2fa" wire:model="require2fa" class="{{ $field }} border-line">
                                @foreach (TwoFactor::REQUIRE as $k => $l)
                                    <option value="{{ $k }}">{{ $l }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="{{ $btn }}">{{ __('Save') }}</button>
                        </div>
                        <p class="mt-1.5 text-2xs text-muted"><x-t text="Everyone protects their own account on the :link page. If you make it required, accounts without it set it up at their first sign-in."><x-slot:link><a href="{{ route('account.security') }}" wire:navigate class="text-accent hover:underline">{{ __('Account security') }}</a></x-slot:link></x-t></p>
                        <table class="mt-3 w-full text-[13px]">
                            <tbody class="divide-y divide-line border-y border-line">
                                @foreach ($users as $u)
                                    <tr wire:key="u-{{ $u->id }}">
                                        <td class="py-2 pr-3">{!! e($u->name) !!} <span class="text-muted">· {{ $u->is_admin ? __('Administrator') : ($u->customer_id ? __('Customer') : __('Laravel team')) }}</span></td>
                                        <td class="py-2 pr-3">
                                            @if ($u->two_factor_confirmed_at)
                                                <x-status-badge :status="new Badge(__('On'), 'ok')" />
                                            @else
                                                <x-status-badge :status="new Badge(__('Off'), 'muted')" />
                                            @endif
                                        </td>
                                        <td class="py-2 text-right">
                                            @if ($u->two_factor_confirmed_at && $u->id !== auth()->id())
                                                <button type="button" wire:click="confirmReset({{ $u->id }})" class="text-[13px] text-muted hover:text-fg" title="{{ __('For someone who lost their phone and has no recovery code') }}">{{ __('Reset') }}</button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </form>

                <form wire:submit="saveSsh" class="{{ $row }}">
                    <span class="sm:pt-2">SSH</span>
                    <div>
                        @if ($sshError)
                            <p class="pt-2 text-muted">{{ $sshError }}</p>
                        @elseif (! ($ssh['installed'] ?? false))
                            <p class="pt-2 text-muted">{{ __('No SSH server is installed on the server.') }}</p>
                        @else
                            <div class="grid items-center gap-x-4 gap-y-3 sm:grid-cols-[10rem_minmax(0,1fr)]">
                                <span>{{ __('Port') }}</span>
                                <div class="flex flex-wrap items-center gap-3">
                                    <span class="num font-mono text-[13px]">{{ implode(', ', $ssh['ports'] ?? [22]) }}</span>
                                    <button type="button" wire:click="openSshPort" @disabled($sshPortChange) class="text-[13px] text-accent hover:underline disabled:opacity-40 disabled:no-underline">{{ __('Change') }}</button>
                                </div>
                                <label for="rootLogin">{{ __('root sign-in') }}</label>
                                <select id="rootLogin" wire:model="rootLogin" class="{{ $field }} w-fit {{ $errors->has('rootLogin') ? 'border-crit' : 'border-line' }}">
                                    @foreach (Ssh::ROOT_LOGIN as $k => $l)
                                        <option value="{{ $k }}">{{ $l }}</option>
                                    @endforeach
                                </select>
                                <span>{{ __('Password sign-in') }}</span>
                                <label class="flex items-center gap-2.5">
                                    <input type="checkbox" wire:model="passwordAuth" class="size-4 accent-accent">
                                    {{ __('On') }}
                                </label>
                            </div>
                            @error('rootLogin')
                                <p class="mt-2 text-[13px] text-crit">{{ $message }}</p>
                            @enderror
                            <p class="mt-2 text-2xs text-muted">
                                @if ($ssh['key_accounts'] ?? [])
                                    <x-t text="Administrator accounts with an SSH key: :key_accounts."><x-slot:key_accounts><span class="font-mono">{{ implode(', ', $ssh['key_accounts']) }}</span></x-slot:key_accounts></x-t>
                                @else
                                    {{ __('No administrator account has an SSH key; password sign-in cannot be turned off.') }}
                                @endif
                                {{ __('FTP (SFTP) accounts always connect with a password.') }}
                            </p>
                            <button type="submit" class="{{ $btn }} mt-3">{{ __('Apply') }}</button>
                        @endif
                    </div>
                </form>
            </div>
        @endif
    </section>

    {{-- 修改 SSH 端口 --}}
    <x-modal :title="__('Change the SSH port')" show="changingSshPort">
        <form wire:submit="saveSshPort">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Change the SSH port') }}</h2>
            <div class="space-y-3 p-5 text-[13.5px]">
                <div class="grid items-start gap-x-4 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]">
                    <label for="new-ssh-port" class="sm:pt-2">{{ __('New port') }}</label>
                    <div>
                        <input id="new-ssh-port" wire:model="sshPort" inputmode="numeric" placeholder="2222" class="{{ $field }} num w-32 font-mono {{ $errors->has('sshPort') ? 'border-crit' : 'border-line' }}">
                        @error('sshPort')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('22, or a free port from 1024 to 65535.') }}</p>
                        @enderror
                    </div>
                </div>
                <p class="text-[13px] text-muted">{{ __('SSH also opens on the new port; port :port_now stays open until you have connected through the new port and closed the old one. The firewall and Fail2ban follow the new port on their own. If there is another firewall in front of your server (in your provider\'s panel), open the new port there too.', ['port_now' => $sshPortNow]) }}</p>
                <p class="text-[13px] text-muted">{{ __('FTP (SFTP) accounts and the sites\' SSH access use the new port too; the connection details on site pages update on their own. The browser SSH terminal is not affected.') }}</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('changingSshPort', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-50">
                    <span wire:loading.remove wire:target="saveSshPort">{{ __('Open the new port') }}</span>
                    <span wire:loading wire:target="saveSshPort">{{ __('Applying…') }}</span>
                </button>
            </div>
        </form>
    </x-modal>

    {{-- 启用防火墙 --}}
    <x-modal :title="__('Turn on the firewall')" show="confirmingFirewall">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Turn on the firewall') }}</h2>
        <div class="space-y-3 p-5 text-[13.5px]">
            <p>{{ __('The server will answer only on the ports allowed by the open rules in the list; connections to other ports will be dropped.') }}</p>
            <p class="text-muted"><x-t text="The panel's port always stays open to your address (:request). You can undo the change with Undo in the notification."><x-slot:request><span class="font-mono">{{ request()->ip() }}</span></x-slot:request></x-t></p>
        </div>
        <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
            <button type="button" wire:click="$set('confirmingFirewall', false)" class="{{ $btn }}">{{ __('Cancel') }}</button>
            <button type="button" wire:click="setFirewall(true)" class="{{ $primary }}">{{ __('Open') }}</button>
        </div>
    </x-modal>

    {{-- 规则 --}}
    <x-modal title="{{ $ruleId ? __('Edit rule') : __('Add rule') }}" show="editingRule">
        <form wire:submit="saveRule">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $ruleId ? __('Edit rule') : __('Add rule') }}</h2>
            <div class="grid items-start gap-x-4 gap-y-3 p-5 text-[13.5px] sm:grid-cols-[7rem_minmax(0,1fr)]">
                <label for="r-name" class="sm:pt-2">{{ __('Name') }}</label>
                <div>
                    <input id="r-name" wire:model="rule.name" maxlength="80" placeholder="{{ __('For example Node application') }}" class="{{ $field }} w-full {{ $errors->has('rule.name') ? 'border-crit' : 'border-line' }}">
                    @error('rule.name') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>
                <label for="r-ports" class="sm:pt-2">{{ __('Ports') }}</label>
                <div>
                    <div class="flex gap-2">
                        <input id="r-ports" wire:model="rule.ports" placeholder="3000, 8080-8090" spellcheck="false" class="{{ $field }} min-w-0 flex-1 font-mono text-[13px] {{ $errors->has('rule.ports') ? 'border-crit' : 'border-line' }}">
                        <select wire:model="rule.protocol" class="{{ $field }} border-line" aria-label="{{ __('Protocol') }}">
                            @foreach (Firewall::PROTOCOLS as $k => $l)
                                <option value="{{ $k }}">{{ $l }}</option>
                            @endforeach
                        </select>
                    </div>
                    @error('rule.ports') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>
                <span class="sm:pt-2">{{ __('Action') }}</span>
                <div class="flex gap-4 pt-2">
                    <label class="flex items-center gap-2"><input type="radio" wire:model.live="rule.action" value="allow" class="accent-accent">{{ __('Allow') }}</label>
                    <label class="flex items-center gap-2"><input type="radio" wire:model.live="rule.action" value="deny" class="accent-accent">{{ __('Block') }}</label>
                </div>
                <label for="r-src" class="sm:pt-2">{{ __('From') }}</label>
                <div>
                    <textarea id="r-src" wire:model="rule.sources" rows="3" spellcheck="false" placeholder="{{ $rule['action'] === 'deny' ? '203.0.113.7' : __('empty: everyone') }}&#10;198.51.100.0/24" class="w-full rounded-md border bg-surface px-3 py-2 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('rule.sources') ? 'border-crit' : 'border-line' }}"></textarea>
                    @error('rule.sources')
                        <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                    @else
                        <p class="mt-1.5 text-2xs text-muted">{{ $rule['action'] === 'deny' ? __('Connections from these addresses are refused even if another rule allows them.') : __('One address or range per line. If left empty, the port is open to everyone.') }}</p>
                    @enderror
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('editingRule', false)" class="{{ $btn }}">{{ __('Cancel') }}</button>
                <button type="submit" class="{{ $primary }}">{{ __('Save') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- WAF 设置 --}}
    <x-modal :title="__('WAF settings')" show="configuringWaf">
        <form wire:submit="saveWafSettings">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('WAF settings') }}</h2>
            <div class="grid items-start gap-x-4 gap-y-3 p-5 text-[13.5px] sm:grid-cols-[8rem_minmax(0,1fr)]">
                <span class="sm:pt-0.5">{{ __('Server mode') }}</span>
                <div class="space-y-2">
                    <label class="flex items-start gap-2"><input type="radio" wire:model="wafMode" value="detect" class="mt-1 accent-accent"><span>{{ __('Monitor only') }}<span class="block text-2xs text-muted">{{ __('Attacks are logged, requests pass. Recommended for new installs.') }}</span></span></label>
                    <label class="flex items-start gap-2"><input type="radio" wire:model="wafMode" value="block" class="mt-1 accent-accent"><span>{{ __('Block') }}<span class="block text-2xs text-muted">{{ __('Requests counted as attacks are refused with 403.') }}</span></span></label>
                    @error('wafMode') <p class="text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>
                <label for="paranoia" class="sm:pt-2">{{ __('Paranoia level') }}</label>
                <div>
                    <select id="paranoia" wire:model="wafParanoia" class="{{ $field }} border-line">
                        <option value="1">{{ __('1 · Few false alarms (recommended)') }}</option>
                        <option value="2">{{ __('2 · Stricter') }}</option>
                        <option value="3">{{ __('3 · Very strict') }}</option>
                        <option value="4">{{ __('4 · Strictest, many false alarms') }}</option>
                    </select>
                    <p class="mt-1.5 text-2xs text-muted">{{ __('All sites without their own mode use this setting.') }}</p>
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('configuringWaf', false)" class="{{ $btn }}">{{ __('Cancel') }}</button>
                <button type="submit" class="{{ $primary }}">{{ __('Apply') }}</button>
            </div>
        </form>
    </x-modal>

    @include('livewire.security.block-modal')

    {{-- 重置两步验证 --}}
    <x-modal :title="__('Reset two-step verification')" show="resetting">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Reset two-step verification') }}</h2>
        <p class="p-5 text-[13.5px]">{{ __('The account will be able to sign in with the password only and will have to set up the authenticator app again. Use it for someone who lost their phone and recovery codes; it cannot be undone.') }}</p>
        <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
            <button type="button" wire:click="$set('resetting', false)" class="{{ $btn }}">{{ __('Cancel') }}</button>
            <button type="button" wire:click="resetTwoFactor" class="flex h-9 items-center rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit hover:brightness-110">{{ __('Reset') }}</button>
        </div>
    </x-modal>
</div>
