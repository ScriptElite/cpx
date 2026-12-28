@php
    use App\Support\DnsRecords;
    $nameservers = $zone->nameservers();
    $cf = $zone->atCloudflare();
    $cfInfo = $zone->cloudflare_info ?? [];
    $cfPending = $zone->cloudflareStatus() === 'pending';
    $isAdmin = auth()->user()->is_admin;
    $ds = $zone->dsRecord();
    $dnskey = $ds ? trim(implode(' ', array_slice(preg_split('/\s+/', (string) ($zone->dnssec_info['dnskey'] ?? '')), 3))) : null;
    $ttlChoices = DnsRecords::TTLS;
    if (! isset($ttlChoices[$defaultTtl])) {
        $ttlChoices = [$defaultTtl => DnsRecords::ttlLabel($defaultTtl)] + $ttlChoices;
    }
@endphp
<div class="space-y-6">
    {{-- 代理处理解析区域期间持续刷新。 --}}
    @if ($zone->status->isBusy())
        <div wire:poll.2s="refreshStatus" hidden></div>
    @endif

    {{-- 标题；位于站点内部时，改由站点页头置于上方。 --}}
    @if ($siteId === null)
        <div>
            <nav class="flex items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
                <a href="{{ route('dns.index') }}" wire:navigate class="flex items-center gap-1 hover:text-accent"><x-icon name="arrow-left" class="size-3.5" />{{ __('Domains & DNS') }}</a>
                <x-icon name="chevron-right" class="size-3.5" />
                <span class="font-mono text-fg">{{ $zone->name }}</span>
            </nav>
            <div class="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
                <div class="flex min-w-0 items-center gap-3">
                    <h1 class="truncate font-mono text-[22px] font-semibold tracking-tight">{{ $zone->name }}</h1>
                    @if ($cfPending)
                        <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-warn-soft px-2 py-0.5 text-2xs font-medium text-warn"><span class="size-1.5 rounded-full bg-warn"></span>{{ __('Waiting for name servers') }}</span>
                    @else
                        <x-status-badge :status="$zone->status" :label="$cf && $zone->status === \App\Enums\ZoneStatus::Active ? __('At Cloudflare') : null" />
                    @endif
                </div>
                <div class="flex flex-wrap gap-2">
                    @if ($cf)
                        <button type="button" wire:click="syncNow" wire:loading.attr="disabled" wire:target="syncNow" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40">
                            <x-icon name="refresh-cw" @class(['animate-spin' => $zone->status->isBusy()]) />{{ __('Sync now') }}
                        </button>
                    @elseif ($canConnect)
                        <button type="button" wire:click="openConnect" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2">
                            <x-icon name="cloud" />{{ __('Connect DNS to Cloudflare') }}
                        </button>
                    @endif
                    @if ($zone->site)
                        <a href="{{ route('sites.show', $zone->site) }}" wire:navigate class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2">
                            <x-icon name="globe" />{{ __('Go to the site') }}
                        </a>
                    @endif
                </div>
            </div>
            <p class="mt-1 text-[13px] text-muted">
                @if ($cf)
                    {{ __('DNS is at Cloudflare. You can change records here or in Cloudflare\'s dashboard; Cpx syncs every 5 minutes.') }}
                @else
                {{ __('Manage this domain\'s DNS records and zone settings.') }}
                @endif
                @if (! $cf && $nameservers)
                    {{ __('Name servers:') }}
                    @foreach ($nameservers as $ns)
                        <span class="font-mono">{{ rtrim($ns, '.') }}</span>{{ $loop->last ? '' : ',' }}
                    @endforeach
                @endif
            </p>
        </div>
    @endif

    @if ($siteId !== null && ($cf || $canConnect))
        <div class="flex flex-wrap items-center gap-3 text-[13px] text-muted">
            <span class="mr-auto">{{ $cf ? __('DNS is at Cloudflare. You can change records here or in Cloudflare\'s dashboard; Cpx syncs every 5 minutes.') : __('DNS is on this server.') }}</span>
            @if ($cf)
                <button type="button" wire:click="syncNow" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-fg hover:bg-surface-2"><x-icon name="refresh-cw" class="size-3.5" />{{ __('Sync now') }}</button>
            @else
                <button type="button" wire:click="openConnect" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-fg hover:bg-surface-2"><x-icon name="cloud" class="size-3.5" />{{ __('Connect DNS to Cloudflare') }}</button>
            @endif
        </div>
    @endif

    @if ($cfPending && ($cfInfo['name_servers'] ?? []) !== [])
        @php $cfNs = $cfInfo['name_servers']; @endphp
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]" x-data="{ copied: false }">
            <span class="absolute inset-y-0 left-0 w-1 bg-warn"></span>
            <x-icon name="triangle-alert" class="text-warn" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('Cloudflare is waiting for this domain') }}</p>
                <p class="mt-0.5 text-[13px] text-muted">
                    <x-t text="At the domain's registrar, set the name servers to :ns. Once the change is seen, Cpx gets the certificate and the site opens; Cpx checks every 5 minutes."><x-slot:ns><span class="font-mono text-fg">{{ implode(', ', $cfNs) }}</span></x-slot:ns></x-t>
                </p>
            </div>
            <button type="button" @click="navigator.clipboard.writeText(@js(implode("\n", $cfNs))); copied = true; setTimeout(() => copied = false, 2000)" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">
                <x-icon name="copy" class="size-3.5" /><span x-show="! copied">{{ __('Copy') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span>
            </button>
        </div>
    @endif
    @if ($cf && $isAdmin && ($cfInfo['ssl'] ?? null) === 'flexible')
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-crit"></span>
            <x-icon name="shield-alert" class="text-crit" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('Cloudflare SSL mode is Flexible') }}</p>
                <p class="mt-0.5 text-[13px] text-muted">{{ __('Visitors end up in an endless redirect: Cloudflare connects over HTTP, Cpx redirects to HTTPS. Full (strict) is safe once the site\'s certificate is ready.') }}</p>
            </div>
            <button type="button" wire:click="strictSsl" class="h-8 rounded-md bg-accent px-3 text-[13px] font-medium text-accent-fg hover:brightness-110">{{ __('Set Full (strict)') }}</button>
        </div>
    @endif

    @if ($zone->status === \App\Enums\ZoneStatus::Failed)
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-crit"></span>
            <x-icon name="triangle-alert" class="text-crit" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ $cf ? __('The last change could not be written to Cloudflare. Cloudflare keeps serving the previous records.') : __('The last change could not be applied to the DNS server. The server keeps publishing the previous records.') }}</p>
                <p class="mt-0.5 font-mono text-[12.5px] break-words text-muted">{{ $zone->last_error }}</p>
            </div>
            <button type="button" wire:click="retry" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">
                <x-icon name="refresh-cw" class="size-3.5" />{{ __('Try again') }}
            </button>
        </div>
    @endif

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
            @foreach (['records' => __('Records'), 'settings' => __('Settings')] as $key => $label)
                <button type="button" role="tab" wire:click="$set('tab', @js($key))" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                        class="-mb-px h-12 border-b-2 whitespace-nowrap {{ $tab === $key ? 'border-accent font-medium text-fg' : 'border-transparent text-muted hover:text-fg' }}">{{ $label }}</button>
            @endforeach
        </div>

        @if ($tab === 'records')
            @if ($cf)
                @php
                    $ssl = $cfInfo['ssl'] ?? null;
                    $dnssecState = $cfInfo['dnssec']['status'] ?? null;
                    $syncedAt = $zone->cloudflare_synced_at;
                @endphp
                <dl class="grid border-b border-line text-[13px] sm:grid-cols-2 lg:grid-cols-4 [&>div]:border-line [&>div]:px-5 [&>div]:py-3.5 max-lg:[&>div]:border-b lg:[&>div:not(:last-child)]:border-r">
                    <div>
                        <dt class="text-2xs text-muted">{{ __('Cloudflare') }}</dt>
                        <dd class="mt-1.5">
                            @if ($cfPending)
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-warn-soft px-2 py-0.5 text-2xs font-medium text-warn"><span class="size-1.5 rounded-full bg-warn"></span>{{ __('Pending') }}</span>
                            @elseif (($cfInfo['status'] ?? null) === 'active')
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-ok-soft px-2 py-0.5 text-2xs font-medium text-ok"><span class="size-1.5 rounded-full bg-ok"></span>{{ __('Active') }}</span>
                            @else
                                <span class="text-muted">{{ $cfInfo['status'] ?? '—' }}</span>
                            @endif
                        </dd>
                        <dd class="mt-1 text-2xs text-muted">
                            @if ($isAdmin && $zone->cloudflareAccount){{ __(':account account', ['account' => $zone->cloudflareAccount->name]) }} · @endif
                            {{ $syncedAt ? __('last synced :when', ['when' => $syncedAt->diffForHumans()]) : __('not synced yet') }}
                        </dd>
                        @php $lc = $cfInfo['last_change'] ?? null; $parts = []; @endphp
                        @if ($lc)
                            @php
                                foreach (['created' => __(':n added'), 'updated' => __(':n updated'), 'deleted' => __(':n deleted'), 'imported' => __(':n taken from Cloudflare'), 'removed' => __(':n deleted at Cloudflare')] as $k => $label) {
                                    if (($lc[$k] ?? 0) > 0) { $parts[] = str_replace(':n', (string) $lc[$k], $label); }
                                }
                            @endphp
                            @if ($parts)<dd class="mt-0.5 text-2xs text-muted" title="{{ $lc['at'] ?? '' }}">{{ __('Last change: :what', ['what' => implode(', ', $parts)]) }}</dd>@endif
                        @endif
                    </div>
                    <div>
                        <dt class="text-2xs text-muted">{{ __('Name servers') }}</dt>
                        @if ($cfPending && ($cfInfo['original_name_servers'] ?? []) !== [])
                            <dd class="mt-1.5 font-mono leading-6">@foreach ($cfInfo['original_name_servers'] as $ns){{ $ns }}<br>@endforeach</dd>
                            <dd class="mt-0.5 text-2xs text-muted">{{ __('At the registrar now') }}</dd>
                        @else
                            <dd class="mt-1.5 font-mono leading-6">@forelse ($cfInfo['name_servers'] ?? [] as $ns){{ $ns }}<br>@empty — @endforelse</dd>
                            <dd class="mt-0.5 text-2xs text-muted">{{ $cfPending ? __('These must be set at the registrar') : __('Correct at the registrar') }}</dd>
                        @endif
                    </div>
                    <div>
                        <dt class="text-2xs text-muted">{{ __('SSL mode') }}</dt>
                        <dd @class(['mt-1.5 text-[13.5px]', 'text-crit' => in_array($ssl, ['flexible', 'off'], true)])>{{ \App\Livewire\Dns\ZoneShow::sslLabel($ssl) }}</dd>
                        <dd class="mt-0.5 text-2xs text-muted">
                            @if ($ssl === 'strict')
                                {{ __('Certificate: Let\'s Encrypt, DNS validation') }}
                            @elseif (isset($cfInfo['ssl_error']))
                                <span title="{{ $cfInfo['ssl_error'] }}">{{ __('Could not be read: the token lacks Zone Settings') }}</span>
                            @else
                                {{ __('Should be Full (strict)') }}
                            @endif
                        </dd>
                    </div>
                    <div>
                        @if ($certificate !== null && $certificate->status !== \App\Enums\CertificateStatus::Active)
                            <dt class="text-2xs text-muted">{{ __('Certificate') }}</dt>
                            <dd class="mt-1.5">
                                @if ($certificate->status === \App\Enums\CertificateStatus::WaitingDns)
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-warn-soft px-2 py-0.5 text-2xs font-medium text-warn"><span class="size-1.5 rounded-full bg-warn"></span>{{ __('Waiting for DNS') }}</span>
                                @else
                                    <x-status-badge :status="$certificate->status" />
                                @endif
                            </dd>
                            <dd class="mt-1 text-2xs text-muted">{{ $cfPending ? __('Issued once the name servers change') : ($certificate->last_error ?? '') }}</dd>
                        @else
                            <dt class="text-2xs text-muted">{{ __('DNSSEC') }}</dt>
                            <dd class="mt-1.5 text-[13.5px]">{{ match ($dnssecState) { 'active' => __('On'), 'pending' => __('Waiting for DS at the registrar'), null => '—', default => __('Off') } }}</dd>
                            <dd class="mt-0.5 text-2xs text-muted">{{ __('At Cloudflare; turned on in the Settings tab') }}</dd>
                        @endif
                    </div>
                </dl>
            @endif
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <button type="button" wire:click="openAdd" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">
                    <x-icon name="plus" />{{ __('Add record') }}
                </button>
                <button type="button" wire:click="deleteSelected" @disabled($selected === [])
                        class="h-9 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2 disabled:cursor-not-allowed disabled:opacity-40">
                    {{ __('Delete') }}{{ $selected ? ' ('.count($selected).')' : '' }}
                </button>
                <button type="button" wire:click="$set('confirmingReset', true)" class="h-9 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Restore default') }}</button>
                <div class="ml-auto flex w-full gap-2 sm:w-auto">
                    <select wire:model.live="type" aria-label="{{ __('Type') }}" class="h-9 rounded-md border border-line bg-surface px-2.5 text-[13.5px]">
                        <option value="">{{ __('All types') }}</option>
                        @foreach (DnsRecords::TYPES as $t)
                            <option value="{{ $t }}">{{ $t }}</option>
                        @endforeach
                    </select>
                    <label class="relative flex-1 sm:w-56 sm:flex-none">
                        <span class="sr-only">{{ __('Search records') }}</span>
                        <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
                        <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search') }}"
                               class="h-9 w-full rounded-md border border-transparent bg-surface-2 pr-3 pl-9 text-[13.5px] outline-none focus:border-accent focus:bg-surface">
                    </label>
                </div>
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[720px] table-fixed text-[13.5px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="w-10 py-2.5 pl-5"><span class="sr-only">{{ __('Select') }}</span></th>
                            <th class="w-[30%] px-3 py-2.5 font-medium">{{ __('Host') }}</th>
                            <th class="w-20 px-3 py-2.5 font-medium">{{ __('Type') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Value') }}</th>
                            @if ($cf)<th class="w-36 px-3 py-2.5 font-medium">{{ __('Cloudflare') }}</th>@endif
                            <th class="w-24 px-3 py-2.5 font-medium">{{ __('TTL') }}</th>
                            <th class="w-24 px-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($records as $r)
                            @php $fqdn = DnsRecords::fqdn($r->name, $zone->name); @endphp
                            <tr wire:key="rec-{{ $r->id }}" class="hover:bg-surface-2/60">
                                <td class="py-3 pl-5"><input type="checkbox" wire:model.live="selected" value="{{ $r->id }}" aria-label="{{ __('Select :fqdn :type', ['fqdn' => $fqdn, 'type' => $r->type]) }}" class="size-4 accent-accent"></td>
                                <td class="truncate px-3 py-3 font-mono text-[13px]" title="{{ $fqdn }}">
                                    @if ($r->name === '@')
                                        {!! e($zone->name) !!}
                                    @else
                                        {!! e($r->name) !!}<span class="text-muted">.{!! e($zone->name) !!}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-3"><span class="rounded border border-line bg-surface-2 px-2 py-0.5 font-mono text-2xs font-medium">{{ $r->type }}</span></td>
                                <td class="px-3 py-3">
                                    <span class="block truncate font-mono text-[13px]" title="{{ $r->content }}">
                                        @if ($r->priority !== null)<span class="text-muted">{{ $r->priority }}</span> @endif{{ $r->content }}
                                    </span>
                                </td>
                                @if ($cf)
                                    <td class="px-3 py-3">
                                        @if ($r->canBeProxied())
                                            <button type="button" wire:click="toggleProxy({{ $r->id }})" title="{{ $r->proxied ? __('Turn proxy off') : __('Turn proxy on') }}"
                                                    @class(['inline-flex items-center gap-1.5 text-[13px] hover:text-accent', 'text-muted' => ! $r->proxied])>
                                                <x-icon name="cloud" @class(['size-4', 'text-[#f38020]' => $r->proxied]) />{{ $r->proxied ? __('Proxied') : __('DNS only') }}
                                            </button>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                @endif
                                <td class="num px-3 py-3 text-muted">{{ $cf && $r->canBeProxied() && $r->proxied ? __('Auto') : DnsRecords::ttlLabel($r->ttl) }}</td>
                                <td class="px-3 py-3 text-right"><button type="button" wire:click="openEdit({{ $r->id }})" class="text-[13px] text-muted hover:text-fg">{{ __('Edit') }}</button></td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ $cf ? 7 : 6 }}" class="px-5 py-8 text-center text-muted">{{ __('No matching records.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="num border-t border-line px-5 py-3 text-2xs text-muted">
                {{ __(':records of :records2 records · last change :updated_at', ['records' => $records->count(), 'records2' => $zone->records->count(), 'updated_at' => \App\Support\When::dateTime($zone->updated_at)]) }}
                @if ($cf) · {{ __('NS and SOA records, which Cloudflare manages itself, are not shown') }} @elseif ($zone->serial) {{ __('· serial :serial', ['serial' => $zone->serial]) }} @endif
            </p>
        @else
            <form wire:submit="saveSettings" class="max-w-3xl px-5 py-5 text-[13.5px]">
                <div class="divide-y divide-line">
                    <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <span>{{ __('Name servers') }}</span>
                        <p class="font-mono text-[13px] leading-6">
                            @forelse ($zone->publicNameservers() as $ns) {{ $ns }}<br> @empty <span class="text-muted">{{ __('No NS record') }}</span> @endforelse
                        </p>
                    </div>
                    @if ($cf && $isAdmin)
                        <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <span class="sm:pt-0.5">{{ __('Cloudflare account') }}</span>
                            <div>
                                <p>{{ $zone->cloudflareAccount?->name ?? '—' }}@if ($cfInfo['account_name'] ?? null) <span class="text-muted">· {{ $cfInfo['account_name'] }}</span>@endif</p>
                                <p class="mt-1 text-2xs text-muted">{{ __('Records are written with this account\'s token. You can renew the token on Domains & DNS → Cloudflare.') }}</p>
                            </div>
                        </div>
                        <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <label for="cf-ssl" class="sm:pt-2">{{ __('SSL mode') }}</label>
                            <div>
                                <select id="cf-ssl" wire:change="setSslMode($event.target.value)" class="h-9 w-full rounded-md border border-line bg-surface px-2.5 sm:w-64">
                                    @if (! in_array($cfInfo['ssl'] ?? null, ['off', 'flexible', 'full', 'strict'], true))<option value="" selected>—</option>@endif
                                    @foreach (['strict', 'full', 'flexible', 'off'] as $m)
                                        <option value="{{ $m }}" @selected(($cfInfo['ssl'] ?? null) === $m)>{{ \App\Livewire\Dns\ZoneShow::sslLabel($m) }}</option>
                                    @endforeach
                                </select>
                                <p class="mt-1 text-2xs text-muted">{{ __('Full (strict): Cloudflare connects to the server over HTTPS and verifies the certificate. Cpx picks it by itself once the certificate is ready.') }}</p>
                            </div>
                        </div>
                    @endif
                    <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <label for="defaultTtl">{{ __('Default TTL') }}</label>
                        <div>
                            <select id="defaultTtl" wire:model.number="defaultTtl" class="h-9 w-full rounded-md border border-line bg-surface px-2.5 sm:w-64">
                                @foreach ($ttlChoices as $seconds => $label)
                                    <option value="{{ $seconds }}">{{ $label }} ({{ $seconds }})</option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-2xs text-muted">{{ __('The TTL of new records and of the SOA record.') }}</p>
                        </div>
                    </div>
                    @if ($cf)
                        @php $cfDs = $cfInfo['dnssec']['ds'] ?? null; $cfDnssec = $cfInfo['dnssec']['status'] ?? null; @endphp
                        <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <span class="sm:pt-0.5">{{ __('DNSSEC') }}</span>
                            <div class="min-w-0">
                                <p>{{ match ($cfDnssec) { 'active' => __('On'), 'pending' => __('On; waiting for the DS record at the registrar'), null => '—', default => __('Off') } }}</p>
                                @if ($cfDs && in_array($cfDnssec, ['active', 'pending'], true))
                                    <div class="mt-2 flex items-start gap-3 rounded-md border border-line px-3 py-2" x-data="{ copied: false }">
                                        <span class="min-w-0 font-mono text-[12.5px] break-all">{{ $cfDs }}</span>
                                        <button type="button" @click="navigator.clipboard.writeText(@js($cfDs)); copied = true; setTimeout(() => copied = false, 2000)" class="shrink-0 text-[13px] text-accent hover:underline"><span x-show="! copied">{{ __('Copy') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span></button>
                                    </div>
                                    <p class="mt-1 text-2xs text-muted">{{ __('Add this DS record at your domain registrar. Remove it there before turning DNSSEC off.') }}</p>
                                @endif
                                @if ($isAdmin)
                                    <button type="button" wire:click="setCloudflareDnssec({{ in_array($cfDnssec, ['active', 'pending'], true) ? 'false' : 'true' }})" wire:confirm="{{ in_array($cfDnssec, ['active', 'pending'], true) ? __('Did you remove the DS record at the registrar? Turned off without that, the domain cannot be found by many resolvers.') : '' }}"
                                            class="mt-2 h-8 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2">{{ in_array($cfDnssec, ['active', 'pending'], true) ? __('Turn DNSSEC off at Cloudflare') : __('Turn DNSSEC on at Cloudflare') }}</button>
                                @endif
                            </div>
                        </div>
                    @else
                    <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <span class="sm:pt-0.5">{{ __('DNSSEC') }}</span>
                        <div class="min-w-0">
                            <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="dnssec" class="size-4 accent-accent">{{ __('Sign the zone') }}</label>
                            @if (! $zone->dnssec)
                                <p class="mt-1 text-2xs text-muted">{{ __('Answers are signed; resolvers that validate reject forged answers. After turning it on, add the DS record at your domain registrar.') }}</p>
                            @elseif ($ds === null)
                                <p class="mt-1 flex items-center gap-1.5 text-2xs text-muted"><x-icon name="loader-circle" class="size-3.5 animate-spin" />{{ __('Creating the key; the DS record will show here in a moment.') }}</p>
                            @else
                                <div class="mt-3 rounded-lg border border-line" x-data="{ copied: null }">
                                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-line px-3.5 py-2.5">
                                        <p class="mr-auto font-medium">{{ __('DS record to add at the registrar') }}</p>
                                        <button type="button" @click="navigator.clipboard.writeText(@js($ds['record'])); copied = 'ds'; setTimeout(() => copied = null, 2000)" class="text-[13px] text-accent hover:underline"><span x-show="copied !== 'ds'">{{ __('Copy the record') }}</span><span x-show="copied === 'ds'" x-cloak>{{ __('Copied') }}</span></button>
                                    </div>
                                    <dl class="divide-y divide-line text-[13px]">
                                        <div class="grid gap-1 px-3.5 py-2 sm:grid-cols-[150px_1fr] sm:gap-3"><dt class="text-muted">{{ __('Key tag') }}</dt><dd class="num font-mono">{{ $ds['key_tag'] }}</dd></div>
                                        <div class="grid gap-1 px-3.5 py-2 sm:grid-cols-[150px_1fr] sm:gap-3"><dt class="text-muted">{{ __('Algorithm') }}</dt><dd><span class="font-mono">{{ $ds['algorithm'] }}</span> <span class="text-muted">(ECDSAP256SHA256)</span></dd></div>
                                        <div class="grid gap-1 px-3.5 py-2 sm:grid-cols-[150px_1fr] sm:gap-3"><dt class="text-muted">{{ __('Digest type') }}</dt><dd><span class="font-mono">2</span> <span class="text-muted">(SHA-256)</span></dd></div>
                                        <div class="grid gap-1 px-3.5 py-2 sm:grid-cols-[150px_1fr] sm:gap-3">
                                            <dt class="text-muted">{{ __('Summary') }}</dt>
                                            <dd class="flex min-w-0 items-start gap-3">
                                                <span class="min-w-0 font-mono break-all">{{ $ds['digest'] }}</span>
                                                <button type="button" @click="navigator.clipboard.writeText(@js($ds['digest'])); copied = 'digest'; setTimeout(() => copied = null, 2000)" class="shrink-0 text-accent hover:underline"><span x-show="copied !== 'digest'">{{ __('Copy') }}</span><span x-show="copied === 'digest'" x-cloak>{{ __('Copied') }}</span></button>
                                            </dd>
                                        </div>
                                    </dl>
                                    @if ($dnskey)
                                        <details class="border-t border-line px-3.5 py-2 text-[13px]">
                                            <summary class="cursor-pointer text-accent">{{ __('If the registrar asks for the public key (DNSKEY)') }}</summary>
                                            <dl class="mt-2 space-y-1.5">
                                                <div class="grid gap-1 sm:grid-cols-[150px_1fr] sm:gap-3"><dt class="text-muted">{{ __('Flags / Protocol') }}</dt><dd class="font-mono">257 / 3</dd></div>
                                                <div class="grid gap-1 sm:grid-cols-[150px_1fr] sm:gap-3">
                                                    <dt class="text-muted">{{ __('Public key') }}</dt>
                                                    <dd class="flex min-w-0 items-start gap-3">
                                                        <span class="min-w-0 font-mono break-all">{{ $dnskey }}</span>
                                                        <button type="button" @click="navigator.clipboard.writeText(@js($dnskey)); copied = 'key'; setTimeout(() => copied = null, 2000)" class="shrink-0 text-accent hover:underline"><span x-show="copied !== 'key'">{{ __('Copy') }}</span><span x-show="copied === 'key'" x-cloak>{{ __('Copied') }}</span></button>
                                                    </dd>
                                                </div>
                                            </dl>
                                        </details>
                                    @endif
                                </div>
                                <p class="mt-2 text-2xs text-muted">{{ __('Enter these values in your registrar\'s DNSSEC section; once the registrar publishes them, the domain is validated. Remove the DS record at the registrar before turning DNSSEC off.') }}</p>
                            @endif
                        </div>
                    </div>
                    @endif
                    @if ($cf && $isAdmin)
                        <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <span class="sm:pt-0.5">{{ __('Back to this server') }}</span>
                            <div>
                                <button type="button" wire:click="$set('confirmingDetach', true)" class="h-8 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2">{{ __('Move DNS back to this server') }}</button>
                                <p class="mt-1 text-2xs text-muted">{{ __('The zone is served from this server\'s DNS again; nothing is changed at Cloudflare.') }}</p>
                            </div>
                        </div>
                    @endif
                </div>
                @unless ($cf)
                <details class="mt-2" @if ($errors->hasAny(['hostmaster', 'refresh', 'retry', 'expire', 'minimum'])) open @endif>
                    <summary class="cursor-pointer py-2 text-[13px] text-accent">{{ __('Advanced (SOA)') }}</summary>
                    <div class="divide-y divide-line">
                        <div class="grid items-center gap-2 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <span>{{ __('Primary name server') }}</span>
                            <span class="font-mono text-[13px]">{{ $nameservers[0] ?? '—' }}</span>
                        </div>
                        <div class="grid items-center gap-2 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <label for="hostmaster">{{ __('Administrator email') }}</label>
                            <div>
                                <input id="hostmaster" wire:model="hostmaster" spellcheck="false" class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent sm:w-80 {{ $errors->has('hostmaster') ? 'border-crit' : 'border-line' }}">
                                @error('hostmaster') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <div class="grid items-center gap-2 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <span>{{ __('Serial number') }}</span>
                            <span class="num font-mono text-[13px]">{{ $zone->serial ?? '—' }}</span>
                        </div>
                        @foreach ([['refresh', 'retry', __('Refresh / Retry')], ['expire', 'minimum', __('Expire / Negative TTL')]] as [$a, $b, $label])
                            <div class="grid items-center gap-2 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                                <label for="{{ $a }}">{{ $label }}</label>
                                <div>
                                    <div class="flex items-center gap-2">
                                        <input id="{{ $a }}" wire:model.number="{!! $a !!}" inputmode="numeric" class="num h-9 w-28 rounded-md border bg-surface px-3 outline-none focus:border-accent {{ $errors->has($a) ? 'border-crit' : 'border-line' }}">
                                        <span class="text-muted">/</span>
                                        <input aria-label="{{ explode(' / ', $label)[1] }}" wire:model.number="{!! $b !!}" inputmode="numeric" class="num h-9 w-28 rounded-md border bg-surface px-3 outline-none focus:border-accent {{ $errors->has($b) ? 'border-crit' : 'border-line' }}">
                                        <span class="text-[13px] text-muted">{{ __('s') }}</span>
                                    </div>
                                    @error($a) <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                                    @error($b) <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                                </div>
                            </div>
                        @endforeach
                    </div>
                </details>
                @endunless
                <div class="mt-5 flex flex-wrap gap-2">
                    <button type="submit" class="h-9 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
                    <button type="button" wire:click="export" class="flex h-9 items-center gap-2 rounded-md border border-line px-3.5 hover:bg-surface-2 sm:ml-auto">
                        <x-icon name="download" />{{ __('Export the zone file') }}
                    </button>
                </div>
            </form>
        @endif
    </section>

    @include('livewire.dns.record-modal', ['suffix' => '.'.$zone->name, 'proxiable' => $cf])

    {{-- 将 DNS 连接到 Cloudflare --}}
    @if ($canConnect)
    <x-modal :title="__('Connect :zone DNS to Cloudflare', ['zone' => $zone->name])" show="connecting" size="max-w-4xl">
        <form wire:submit="connectCloudflare" class="flex max-h-[calc(100vh-2rem)] flex-col">
            <h2 class="flex h-12 shrink-0 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Connect :zone DNS to Cloudflare', ['zone' => $zone->name]) }}</h2>
            <div class="space-y-4 overflow-y-auto p-5 text-[13.5px]">
                @if ($connectError)
                    <p class="relative overflow-hidden rounded-md bg-crit-soft py-2.5 pr-3 pl-4 text-[13px] text-crit"><span class="absolute inset-y-0 left-0 w-1 bg-crit"></span>{{ $connectError }}</p>
                @endif
                @if ($connectPlan)
                    <div class="grid items-center gap-2 sm:grid-cols-[180px_1fr] sm:gap-6">
                        <span>{{ __('Cloudflare account') }}</span>
                        <p class="rounded-md border border-line px-3 py-2">{{ $connectPlan['account'] }} <span class="text-muted">· {{ ($connectPlan['zone']['status'] ?? '') === 'active' ? __(':zone found here, active', ['zone' => $zone->name]) : __(':zone found here, waiting for name servers', ['zone' => $zone->name]) }}</span></p>
                    </div>
                    @if ($connectPlan['rows'] === [])
                        <p>{{ __('The records on both sides were compared; all :count are the same.', ['count' => $connectPlan['same']]) }}</p>
                    @else
                        <p>{{ __('The records on both sides were compared. :count are the same. The differences:', ['count' => $connectPlan['same']]) }}</p>
                        <div class="overflow-x-auto rounded-md border border-line">
                            <table class="w-full min-w-[720px] table-fixed text-[13px]">
                                <thead>
                                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                                        <th class="w-[22%] py-2.5 pr-3 pl-4 font-medium">{{ __('Host') }}</th>
                                        <th class="w-20 px-3 py-2.5 font-medium">{{ __('Type') }}</th>
                                        <th class="px-3 py-2.5 font-medium">{{ __('At Cloudflare') }}</th>
                                        <th class="px-3 py-2.5 font-medium">{{ __('In Cpx') }}</th>
                                        <th class="w-48 py-2.5 pr-4 pl-3 font-medium">{{ __('What to do') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-line">
                                    @foreach ($connectPlan['rows'] as $row)
                                        <tr wire:key="plan-{{ $row['key'] }}">
                                            <td class="truncate py-2.5 pr-3 pl-4 font-mono" title="{{ DnsRecords::fqdn($row['name'], $zone->name) }}">{{ $row['name'] === '@' ? $zone->name : $row['name'] }}</td>
                                            <td class="px-3 py-2.5 font-mono text-2xs">{{ $row['type'] }}</td>
                                            <td class="px-3 py-2.5 font-mono">@forelse ($row['cloudflare'] as $v)<span class="block truncate" title="{{ $v }}">{{ $v }}</span>@empty<span class="text-muted">{{ __('none') }}</span>@endforelse</td>
                                            <td class="px-3 py-2.5 font-mono">@forelse ($row['cpx'] as $v)<span class="block truncate" title="{{ $v }}">{{ $v }}</span>@empty<span class="text-muted">{{ __('none') }}</span>@endforelse</td>
                                            <td class="py-2 pr-4 pl-3">
                                                <select wire:model="connectChoices.{!! $row['key'] !!}" aria-label="{{ __('What to do') }}" class="h-8 w-full rounded-md border border-line bg-surface px-2 text-[13px]">
                                                    @foreach (\App\Services\Cloudflare\CloudflareZones::CHOICES[$row['kind']] as $c)
                                                        <option value="{{ $c }}">{{ match ($c) { 'cpx' => __('Write Cpx\'s'), 'cloudflare' => __('Keep Cloudflare\'s'), 'import' => __('Take into Cpx'), 'delete' => __('Delete at Cloudflare'), 'push' => __('Add to Cloudflare'), default => __('Delete in Cpx') } }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                    <ul class="list-disc space-y-1 pl-5 text-[13px] text-muted">
                        <li>{{ __('Once connected, you can change records in Cpx or in Cloudflare\'s dashboard; Cpx syncs every 5 minutes. If the same record changes in both places, the one in Cpx wins.') }}</li>
                        <li>{{ __('This server\'s DNS (PowerDNS) stops serving :zone. You can go back at any time with Settings → "Move DNS back to this server"; nothing is changed at Cloudflare.', ['zone' => $zone->name]) }}</li>
                        <li>{{ __('Certificate renewals then use DNS validation (Cloudflare); wildcard certificates become possible too.') }}</li>
                    </ul>
                @elseif (! $connectError)
                    <p class="flex items-center gap-2 text-muted"><x-icon name="loader-circle" class="animate-spin" />{{ __('Looking at Cloudflare…') }}</p>
                @endif
            </div>
            <div class="flex shrink-0 justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('connecting', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" @disabled(! $connectPlan) wire:loading.attr="disabled" wire:target="connectCloudflare" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Connect and sync') }}</button>
            </div>
        </form>
    </x-modal>

    @endif

    {{-- 指回此服务器 --}}
    @if ($cf && $isAdmin)
    <x-modal :title="__('Move DNS back to this server')" show="confirmingDetach" size="max-w-md">
        <div class="p-5 text-[13.5px]">
            <p class="font-semibold">{{ __('Serve :zone from this server again?', ['zone' => $zone->name]) }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('The panel\'s records are written to this server\'s DNS and name server records are added. The zone and records at Cloudflare stay as they are but are no longer synced. Visitors come here once the registrar lists this server\'s name servers.') }}</p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('confirmingDetach', false)" class="h-9 rounded-md border border-line px-3.5 hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="detachCloudflare" class="h-9 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110">{{ __('Undo') }}</button>
            </div>
        </div>
    </x-modal>
    @endif

    {{-- 关闭 DNSSEC --}}
    <x-modal :title="__('Turn DNSSEC off')" show="confirmingDnssecOff" size="max-w-md">
        <div class="p-5 text-[13.5px]">
            <p class="font-semibold">{{ __('Did you remove the DS record at the registrar?') }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('If the signatures go while the registrar still lists the DS record, resolvers that check them (Google, Cloudflare and many internet providers) cannot find this domain. Remove the DS record first and wait a day. The key is kept; when you turn DNSSEC on again, the same DS record is valid.') }}</p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="keepDnssec" class="h-9 rounded-md border border-line px-3.5 hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="confirmDnssecOff" class="h-9 rounded-md bg-crit px-3.5 font-medium text-on-crit">{{ __('Turn DNSSEC off') }}</button>
            </div>
        </div>
    </x-modal>

    {{-- 恢复默认 --}}
    <x-modal :title="__('Restore default')" show="confirmingReset" size="max-w-md">
        <div class="p-5 text-[13.5px]">
            <p class="font-semibold">{{ __('Return the DNS zone to the defaults?') }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('All records added or changed by hand are deleted; the records of the server template are written again. Right afterwards you can return to the old records with "Undo".') }}</p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('confirmingReset', false)" class="h-9 rounded-md border border-line px-3.5 hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="resetToTemplate" class="h-9 rounded-md bg-crit px-3.5 font-medium text-on-crit">{{ __('Restore default') }}</button>
            </div>
        </div>
    </x-modal>
</div>
