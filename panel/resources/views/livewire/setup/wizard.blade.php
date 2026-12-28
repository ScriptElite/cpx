@php
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $row = 'grid items-start gap-2 py-3.5 sm:grid-cols-[200px_1fr] sm:gap-6';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2 disabled:cursor-not-allowed disabled:opacity-40';
    $primary = 'h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-50';
    $slugs = array_keys($steps);
    $number = array_search($step, $slugs, true);
    $mark = fn (string $state) => match ($state) {
        'done' => ['circle-check', 'text-ok'],
        'skipped' => ['circle-dashed', 'text-warn'],
        default => ['circle', 'text-muted'],
    };
    $error = fn (string $name) => $errors->has($name) ? 'border-crit' : 'border-line';
@endphp
<div class="grid items-start gap-6 md:grid-cols-[230px_minmax(0,1fr)]">
    {{-- 步骤 --}}
    <nav class="scroll-thin flex gap-0.5 overflow-x-auto overflow-y-hidden rounded-xl border border-line bg-surface p-2 text-[13.5px] md:sticky md:top-6 md:flex-col" aria-label="{{ __('Setup steps') }}">
        <span class="flex h-9 shrink-0 items-center gap-2.5 rounded-md px-3 whitespace-nowrap text-muted">
            <x-icon name="circle-check" class="size-4 text-ok" />{{ __('Administrator account') }}
        </span>
        @foreach ($steps as $slug => $name)
            @php [$icon, $color] = $mark($checklist[$slug]['state']); $on = $step === $slug; @endphp
            <button type="button" wire:click="go(@js($slug))" @if ($on) aria-current="step" x-init="$el.scrollIntoView({ block: 'nearest', inline: 'center' })" @endif
                    class="flex h-9 shrink-0 items-center gap-2.5 rounded-md px-3 text-left whitespace-nowrap {{ $on ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface-2 hover:text-fg' }}">
                <x-icon :name="$icon" class="size-4 {{ $on ? '' : $color }}" />{{ __($name) }}
            </button>
        @endforeach
        <button type="button" wire:click="go('summary')" @if ($step === 'summary') aria-current="step" @endif
                class="flex h-9 shrink-0 items-center gap-2.5 rounded-md px-3 text-left whitespace-nowrap {{ $step === 'summary' ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface-2 hover:text-fg' }}">
            <x-icon name="list-checks" class="size-4" />{{ __('Summary') }}
        </button>
    </nav>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="border-b border-line px-5 py-4">
            <p class="text-2xs font-medium tracking-wide text-muted uppercase">
                {{ $step === 'summary' ? __('Setup · last step') : __('Setup · step :n of :total', ['n' => $number + 2, 'total' => count($steps) + 2]) }}
            </p>
            <h1 class="mt-1 text-[18px] font-semibold tracking-tight">
                @switch($step)
                    @case('server') {{ __('The server\'s name, address and time') }} @break
                    @case('nameservers') {{ __('Name servers') }} @break
                    @case('panel') {{ __('Panel address') }} @break
                    @case('notifications') {{ __('Notifications') }} @break
                    @case('firewall') {{ __('Firewall') }} @break
                    @case('defaults') {{ __('Defaults for new sites') }} @break
                    @case('backups') {{ __('Backups') }} @break
                    @default {{ __('Summary') }}
                @endswitch
            </h1>
            <p class="mt-1 text-[13px] text-muted">
                @switch($step)
                    @case('server') {{ __('The server\'s own name (host name), the IP addresses DNS records use, the time zone and the language.') }} @break
                    @case('nameservers') {{ __('Your own name servers, so your domains can use this server as their name server. You can change them later under Domains & DNS → Settings.') }} @break
                    @case('panel') {{ __('Open the panel on the server\'s name, on a separate name, or only on its IP address and port. If you choose a name, its certificate comes from Let\'s Encrypt.') }} @break
                    @case('notifications') {{ __('Where email goes when there is a problem with a certificate, a backup, disk space or a stopped service.') }} @break
                    @case('firewall') {{ __('While it is on, the server answers only on the ports Cpx uses. Your current connection to the panel is never cut.') }} @break
                    @case('defaults') {{ __('The web server and PHP version a new site starts with, and which Cpx releases are offered.') }} @break
                    @case('backups') {{ __('The server backup takes every site, database and mailbox every day.') }} @break
                    @default {{ __('What is done and what is left. Open steps are also shown on Overview until you finish.') }}
                @endswitch
            </p>
        </div>

        <form wire:submit="save" class="px-5 py-2 text-[13.5px]">
            @switch($step)
                @case('server')
                    <div class="divide-y divide-line">
                        <div class="{{ $row }}">
                            <label for="hostname" class="sm:pt-2">{{ __('Server name') }}</label>
                            <div>
                                <input id="hostname" wire:model="hostname" spellcheck="false" autocomplete="off" placeholder="srv1.example.com" class="{{ $field }} font-mono sm:w-80 {{ $error('hostname') }}">
                                @error('hostname')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1.5 text-2xs text-muted">{{ __('A fully qualified name with dots (FQDN). The mail server introduces itself with it; also point the IP address\'s reverse DNS (PTR) record at it in your provider\'s panel.') }}</p>@enderror
                            </div>
                        </div>
                        <div class="{{ $row }}">
                            <label for="ipv4" class="sm:pt-2">{{ __('IPv4 address') }}</label>
                            <div>
                                <input id="ipv4" wire:model="ipv4" list="ipv4-found" spellcheck="false" autocomplete="off" class="{{ $field }} font-mono sm:w-80 {{ $error('ipv4') }}">
                                <datalist id="ipv4-found">@foreach ($detected['ipv4'] as $ip)<option value="{{ $ip }}">@endforeach</datalist>
                                @error('ipv4')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1.5 text-2xs text-muted">{{ $detected['ipv4'] ? __('Found on the server: :list. If the server is behind NAT, enter the address seen from outside.', ['list' => implode(', ', $detected['ipv4'])]) : __('Written into the A records of sites and name servers.') }}</p>@enderror
                            </div>
                        </div>
                        <div class="{{ $row }}">
                            <label for="ipv6" class="sm:pt-2">{{ __('IPv6 address') }}</label>
                            <div>
                                <input id="ipv6" wire:model="ipv6" list="ipv6-found" spellcheck="false" autocomplete="off" placeholder="{{ __('optional') }}" class="{{ $field }} font-mono sm:w-80 {{ $error('ipv6') }}">
                                <datalist id="ipv6-found">@foreach ($detected['ipv6'] as $ip)<option value="{{ $ip }}">@endforeach</datalist>
                                @error('ipv6')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1.5 text-2xs text-muted">{{ __('Leave it empty to write no AAAA records.') }}</p>@enderror
                            </div>
                        </div>
                        <div class="{{ $row }}">
                            <label for="timezone" class="sm:pt-2">{{ __('Time zone') }}</label>
                            <div>
                                <select id="timezone" wire:model="timezone" class="{{ $field }} sm:w-80 {{ $error('timezone') }}">
                                    @foreach ($timezones as $zone)
                                        <option value="{{ $zone }}">{{ str_replace('_', ' ', $zone) }}</option>
                                    @endforeach
                                </select>
                                @error('timezone')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1.5 text-2xs text-muted">{{ __('Scheduled tasks, backups and logs follow this time.') }}</p>@enderror
                            </div>
                        </div>
                        <div class="{{ $row }}">
                            <label for="locale" class="sm:pt-2">{{ __('The server\'s language') }}</label>
                            <div>
                                <select id="locale" wire:model="locale" class="{{ $field }} sm:w-80 border-line">
                                    @foreach (\App\Support\Locales::all() as $code => $name)
                                        <option value="{{ $code }}">{{ $name }}</option>
                                    @endforeach
                                </select>
                                <p class="mt-1.5 text-2xs text-muted">{{ __('Administrators and customers who have not chosen their own language, emails and the sign-in page use this language.') }}</p>
                            </div>
                        </div>
                    </div>
                    @break

                @case('nameservers')
                    <div class="divide-y divide-line">
                        <div class="{{ $row }}">
                            <label for="domain" class="sm:pt-2">{{ __('Your own domain') }}</label>
                            <div>
                                <input id="domain" wire:model.live.debounce.400ms="domain" spellcheck="false" autocomplete="off" placeholder="example.com" class="{{ $field }} font-mono sm:w-80 {{ $error('domain') }}">
                                @error('domain')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1.5 text-2xs text-muted">{{ __('Your name servers are named under this domain.') }}</p>@enderror
                            </div>
                        </div>
                        @foreach ([1, 2] as $n)
                            <div class="{{ $row }}">
                                <label for="ns{{ $n }}" class="sm:pt-2">{{ $n === 1 ? __('1st name server') : __('2nd name server') }}</label>
                                <div>
                                    <div class="flex flex-wrap items-center gap-2">
                                        <input id="ns{{ $n }}" wire:model.live.debounce.400ms="ns{{ $n }}" spellcheck="false" autocomplete="off" placeholder="ns{{ $n }}.example.com" class="{{ $field }} font-mono sm:w-60 {{ $error('ns'.$n) }}">
                                        <label for="ns{{ $n }}-ip" class="text-[13px] text-muted">{{ __('IP address') }}</label>
                                        <input id="ns{{ $n }}-ip" wire:model.live.debounce.400ms="ns{{ $n }}Ip" spellcheck="false" autocomplete="off" placeholder="{{ $ipv4 }}" class="{{ $field }} font-mono sm:w-36 {{ $error('ns'.$n.'Ip') }}">
                                    </div>
                                    @error('ns'.$n)<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@enderror
                                    @error('ns'.$n.'Ip')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@enderror
                                    @if ($n === 2 && ! $errors->hasAny(['ns2', 'ns2Ip']))
                                        <p class="mt-1.5 text-2xs text-muted"><x-t text="An empty IP address means this server's (:ip). If a name server runs on another server, or this server has a second IP address, enter that one."><x-slot:ip><span class="font-mono">{{ $ipv4 }}</span></x-slot:ip></x-t></p>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                        <div class="{{ $row }}">
                            <span>{{ __('On this server') }}</span>
                            <div class="space-y-2">
                                <label class="flex items-start gap-2">
                                    <input type="checkbox" wire:model="installDns" class="mt-0.5 size-4 accent-accent" @disabled(($dnsServer['state'] ?? null) === 'ready')>
                                    <span>
                                        {{ __('Install the DNS server (PowerDNS)') }}
                                        <span class="block text-2xs text-muted">{{ ($dnsServer['state'] ?? null) === 'ready' ? __('Installed and running.') : (($dnsServer['state'] ?? null) === 'installing' ? __('Installing…') : __('Takes a few minutes in the background; port 53 is opened.')) }}</span>
                                    </span>
                                </label>
                                <label class="flex items-start gap-2">
                                    <input type="checkbox" wire:model="createZone" class="mt-0.5 size-4 accent-accent">
                                    <span>
                                        <x-t text="Create the DNS zone for :domain"><x-slot:domain><span class="font-mono">{{ $domain ?: 'example.com' }}</span></x-slot:domain></x-t>
                                        <span class="block text-2xs text-muted">{{ __('The A records of the name servers and the server are written into it.') }}</span>
                                    </span>
                                </label>
                                <label class="flex items-start gap-2">
                                    <input type="checkbox" wire:model="createSite" class="mt-0.5 size-4 accent-accent" @disabled($siteExists)>
                                    <span>
                                        <x-t text="Create a site for :domain"><x-slot:domain><span class="font-mono">{{ $domain ?: 'example.com' }}</span></x-slot:domain></x-t>
                                        @error('createSite')<span class="block text-[13px] text-crit">{{ $message }}</span>@else<span class="block text-2xs text-muted">{{ $siteExists ? __('Already in Sites.') : __('Added to Sites with www, the default web server and the default PHP version. You can change them on the site\'s page later.') }}</span>@enderror
                                    </span>
                                </label>
                            </div>
                        </div>
                    </div>
                    <div class="my-3 rounded-lg border border-line bg-info-soft px-4 py-3 text-[13px]">
                        <p class="flex items-center gap-2 font-medium"><x-icon name="info" class="size-4 text-info" />{{ __('What to do at your domain registrar') }}</p>
                        <p class="mt-1 text-muted"><x-t text="Because the name servers are under your own domain, register these two names with their IP addresses as your own name servers (glue / host records) at the registrar you bought :domain from. Then make them the domain's name servers."><x-slot:domain><span class="font-mono text-fg">{{ $domain ?: 'example.com' }}</span></x-slot:domain></x-t></p>
                        <table class="mt-2 font-mono text-[13px]">
                            @foreach ($glue as [$host, $ip])
                                <tr><td class="pr-6">{{ $host ?: '—' }}</td><td>{{ $ip ?: '—' }}</td></tr>
                            @endforeach
                        </table>
                    </div>
                    @break

                @case('panel')
                    <div class="divide-y divide-line">
                        <div class="{{ $row }}">
                            <span class="sm:pt-0.5">{{ __('Address you open the panel on') }}</span>
                            <div class="space-y-3">
                                <label class="flex items-start gap-2">
                                    <input type="radio" wire:model.live="panelMode" value="hostname" class="mt-0.5 size-4 accent-accent">
                                    <span>{{ __('The server\'s name') }}<span class="block font-mono text-[13px] text-muted">https://{{ $serverName ?: 'srv1.example.com' }}:{{ $port }}</span></span>
                                </label>
                                <label class="flex items-start gap-2">
                                    <input type="radio" wire:model.live="panelMode" value="custom" class="mt-0.5 size-4 accent-accent">
                                    <span class="flex-1">{{ __('A separate name') }}
                                        @if ($panelMode === 'custom')
                                            <input id="panel-hostname" wire:model="panelHostname" spellcheck="false" autocomplete="off" placeholder="panel.example.com" class="{{ $field }} mt-1.5 block font-mono sm:w-80 {{ $error('panelHostname') }}">
                                        @endif
                                    </span>
                                </label>
                                <label class="flex items-start gap-2">
                                    <input type="radio" wire:model.live="panelMode" value="ip" class="mt-0.5 size-4 accent-accent">
                                    <span>{{ __('Only the IP address and port') }}<span class="block font-mono text-[13px] text-muted">https://{{ $panelIp ?: '203.0.113.10' }}:{{ $port }}</span></span>
                                </label>
                                @error('panelHostname')<p class="text-[13px] text-crit">{{ $message }}</p>@else<p class="text-2xs text-muted">{{ __('The panel\'s name cannot be a site\'s or the mail server\'s name; the mail server uses a separate name such as mail.example.com. If your domain\'s DNS zone is on this server, the A record is added for you. The panel always works on its IP address.') }}</p>@enderror
                            </div>
                        </div>
                        @if ($panelMode !== 'ip')
                            <div class="{{ $row }}">
                                <span>{{ __('Certificate') }}</span>
                                <label class="flex items-start gap-2">
                                    <input type="checkbox" wire:model="issueCertificate" class="mt-0.5 size-4 accent-accent">
                                    <span>
                                        {{ __('Get a Let\'s Encrypt certificate') }}
                                        <span class="block text-2xs text-muted">{{ __('If the name does not point here yet, it is retried every hour. Until then the panel uses a self-signed certificate, which is why the browser warns.') }}</span>
                                    </span>
                                </label>
                            </div>
                        @else
                            <div class="{{ $row }}">
                                <span>{{ __('Certificate') }}</span>
                                <p class="text-[13px] text-muted">{{ __('Let\'s Encrypt does not issue certificates for an IP address; the panel uses a self-signed certificate and the browser shows a warning. To give it a name later, use Settings → General.') }}</p>
                            </div>
                        @endif
                        <div class="{{ $row }}">
                            <span>{{ __('Panel port') }}</span>
                            <div>
                                <span class="num font-mono text-[13px]">{{ $port }}</span>
                                <p class="mt-1.5 text-2xs text-muted">{{ __('To change it, use Settings → General; the old port stays open until you confirm from the new one.') }}</p>
                            </div>
                        </div>
                    </div>
                    @break

                @case('notifications')
                    <div class="divide-y divide-line">
                        <div class="{{ $row }}">
                            <label for="emails" class="sm:pt-2">{{ __('Email addresses') }}</label>
                            <div>
                                <input id="emails" wire:model="emails" spellcheck="false" autocomplete="off" class="{{ $field }} {{ $error('emails') }}">
                                @error('emails')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1.5 text-2xs text-muted">{{ __('Separate with commas; up to 10 addresses. The webhook and which events are reported are under Settings → Notifications.') }}</p>@enderror
                            </div>
                        </div>
                    </div>
                    @if ($mailProblem)
                        <div class="my-3 rounded-lg border border-line bg-warn-soft px-4 py-3 text-[13px]">
                            <p class="font-medium">{{ __('Email cannot be sent yet') }}</p>
                            <p class="mt-1 text-muted">{{ $mailProblem }} <a href="{{ route('settings.notifications') }}" class="text-accent hover:underline">{{ __('Outgoing mail settings') }}</a></p>
                        </div>
                    @endif
                    @break

                @case('firewall')
                    <div class="py-3">
                        @if ($firewallOn)
                            <p class="flex items-center gap-2"><x-icon name="circle-check" class="size-4 text-ok" />{{ __('The firewall is on.') }}</p>
                        @else
                            <p>{{ __('Once it is on, only these ports stay open:') }}</p>
                        @endif
                        <table class="mt-3 w-full text-[13px]">
                            @foreach ($firewallServices as $s)
                                <tr class="border-t border-line">
                                    <td class="py-2 pr-4">{{ $s['name'] }}</td>
                                    <td class="num py-2 pr-4 font-mono">{{ $s['ports'] }}</td>
                                    <td class="py-2 text-muted">{{ $s['help'] }}</td>
                                </tr>
                            @endforeach
                        </table>
                        <p class="mt-3 text-2xs text-muted">{{ __('The SSH port is read from the server, so a non-standard port stays open too. Rules, and turning services such as mail and DNS on or off, are under Security → Firewall.') }}</p>
                        @error('firewall')<p class="mt-2 text-[13px] text-crit">{{ $message }}</p>@enderror
                    </div>
                    @break

                @case('defaults')
                    <div class="divide-y divide-line">
                        <div class="{{ $row }}">
                            <label for="web-stack" class="sm:pt-2">{{ __('Web server') }}</label>
                            <div>
                                <select id="web-stack" wire:model="webStack" class="{{ $field }} sm:w-80 {{ $error('webStack') }}">
                                    <option value="{{ \App\Models\Site::NGINX }}">Nginx</option>
                                    <option value="{{ \App\Models\Site::APACHE }}" @disabled(! $apacheInstalled)>{{ $apacheInstalled ? __('Apache (behind Nginx)') : __('Apache (not installed)') }}</option>
                                </select>
                                @error('webStack')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1.5 text-2xs text-muted">{{ __('Install Apache from Software for sites that need .htaccess. Each site can also choose its own.') }}</p>@enderror
                            </div>
                        </div>
                        <div class="{{ $row }}">
                            <label for="php-version" class="sm:pt-2">{{ __('PHP version') }}</label>
                            <div>
                                <select id="php-version" wire:model="phpVersion" @disabled(! $phpVersions) class="{{ $field }} sm:w-80 {{ $error('phpVersion') }}">
                                    @forelse ($phpVersions as $v)
                                        <option value="{{ $v }}">PHP {{ $v }}</option>
                                    @empty
                                        <option value="">{{ __('No PHP version installed') }}</option>
                                    @endforelse
                                </select>
                                @error('phpVersion')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1.5 text-2xs text-muted">{{ __('Other versions are installed under Services → PHP versions.') }}</p>@enderror
                            </div>
                        </div>
                        <div class="{{ $row }}">
                            <span class="sm:pt-0.5">{{ __('Cpx updates') }}</span>
                            <div class="space-y-2">
                                @foreach (\App\Services\Updates\Updates::CHANNELS as $value => $name)
                                    <label class="flex items-start gap-2">
                                        <input type="radio" wire:model="channel" value="{{ $value }}" class="mt-0.5 size-4 accent-accent">
                                        <span>{{ __($name) }}<span class="block text-2xs text-muted">{{ $value === 'stable' ? __('Stable releases only. Recommended.') : __('Pre-releases are offered too; for test servers.') }}</span></span>
                                    </label>
                                @endforeach
                                <p class="text-2xs text-muted">{{ __('New releases are checked every day at 04:30; nothing is installed until you start it.') }}</p>
                            </div>
                        </div>
                    </div>
                    @break

                @case('backups')
                    <div class="divide-y divide-line">
                        <div class="{{ $row }}">
                            <span>{{ __('Daily server backup') }}</span>
                            <label class="flex items-start gap-2">
                                <input type="checkbox" wire:model="backups" class="mt-0.5 size-4 accent-accent">
                                <span>{{ __('On') }}<span class="block text-2xs text-muted">{{ __('A full backup on Sundays, incremental on other days; the last 7 days, 4 weeks and 3 months are kept.') }}</span></span>
                            </label>
                        </div>
                        <div class="{{ $row }}">
                            <label for="backup-time" class="sm:pt-2">{{ __('Time') }}</label>
                            <div>
                                <input id="backup-time" type="time" wire:model="backupTime" class="{{ $field }} num sm:w-32 {{ $error('backupTime') }}">
                                @error('backupTime')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@enderror
                            </div>
                        </div>
                        <div class="{{ $row }}">
                            <span>{{ __('Where') }}</span>
                            <div>
                                <span>{{ $backupTarget ? $backupTarget->name : __('This server\'s disk') }}</span>
                                @unless ($backupTarget)
                                    <p class="mt-1.5 text-2xs text-warn">{{ __('If the server fails, its backups go with it. We recommend adding an S3 or SFTP destination.') }}</p>
                                @endunless
                                <a href="{{ route('backups.index', ['tab' => 'destinations']) }}" class="mt-1.5 inline-block text-[13px] text-accent hover:underline">{{ __('Add a backup destination') }}</a>
                            </div>
                        </div>
                    </div>
                    @break

                @default
                    <ul class="divide-y divide-line">
                        <li class="flex items-center gap-3 py-3">
                            <x-icon name="circle-check" class="size-4 text-ok" />
                            <span class="flex-1">{{ __('Administrator account') }}</span>
                            <span class="truncate text-[13px] text-muted">{{ auth()->user()->email }}</span>
                        </li>
                        @foreach ($checklist as $item)
                            @php [$icon, $color] = $mark($item['state']); @endphp
                            <li class="flex items-center gap-3 py-3">
                                <x-icon :name="$icon" class="size-4 {{ $color }}" />
                                <span class="flex-1">{{ $item['name'] }}</span>
                                <span class="truncate text-[13px] {{ $item['state'] === 'done' ? 'text-muted' : 'text-warn' }}">
                                    {{ $item['state'] === 'done' ? ($item['detail'] ?? __('OK')) : ($item['state'] === 'skipped' ? __('Left for later') : __('Not done')) }}
                                </span>
                                @if ($item['state'] !== 'done')
                                    <button type="button" wire:click="go('{{ $item['step'] }}')" class="text-[13px] text-accent hover:underline">{{ __('Open') }}</button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if (\App\Models\Setting::get('setup.domain'))
                        <div class="my-3 rounded-lg border border-line bg-info-soft px-4 py-3 text-[13px]">
                            <p class="font-medium">{{ __('Remember') }}</p>
                            <ul class="mt-1 list-disc space-y-1 pl-5 text-muted">
                                <li>{{ __('Create the name servers\' glue (host) records at your domain registrar:') }} <span class="font-mono text-fg">{{ collect($glue)->map(fn ($g) => $g[0].' → '.$g[1])->join(', ') }}</span></li>
                                <li>{{ __('In your server provider\'s panel, point the IP address\'s reverse DNS (PTR) record at the server\'s name; mail needs it.') }}</li>
                            </ul>
                        </div>
                    @endif
            @endswitch

            <div class="flex flex-wrap items-center gap-2 border-t border-line py-4">
                @if ($step === 'summary')
                    <button type="button" wire:click="finish" class="{{ $primary }}">{{ __('Finish setup') }}</button>
                    <span class="text-2xs text-muted">{{ __('You can finish the open steps later from Overview or Settings → Setup wizard.') }}</span>
                @else
                    <button type="submit" wire:loading.attr="disabled" wire:target="save" class="{{ $primary }}">
                        {{ $step === 'firewall' ? ($firewallOn ? __('Continue') : __('Turn on the firewall and continue')) : __('Save and continue') }}
                    </button>
                    <button type="button" wire:click="skip" class="{{ $btn }}">{{ __('Later') }}</button>
                @endif
                @if ($step !== 'server')
                    <button type="button" wire:click="back" class="ml-auto text-[13px] text-muted hover:text-fg">{{ __('Back') }}</button>
                @endif
            </div>
        </form>
    </section>
</div>
