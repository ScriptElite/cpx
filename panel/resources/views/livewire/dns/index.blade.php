@php $admin = auth()->user()->is_admin; @endphp
<div class="space-y-6">
    {{-- 代理处理解析区域或安装 PowerDNS 期间持续刷新。 --}}
    @if ($busy)
        <div wire:poll.2s hidden></div>
    @endif
    @if ($server['state'] === 'installing')
        <div wire:poll.3s="refreshServer" hidden></div>
    @endif

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-[22px] font-semibold tracking-tight">{{ __('Domains & DNS') }}</h1>
            <p class="mt-1 text-[13px] text-muted">{{ __(':admin Click a domain to see its records.', ['admin' => $admin ? __('Domains hosted on the server.') : __('The domains of your sites.')]) }}</p>
        </div>
        @if ($admin)
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('dns.cloudflare') }}" wire:navigate class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2">
                    <x-icon name="cloud" />{{ __('Cloudflare') }}
                </a>
                <a href="{{ route('dns.settings') }}" wire:navigate class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2">
                    <x-icon name="settings" />{{ __('Server DNS settings') }}
                </a>
            </div>
        @endif
    </div>

    {{-- PowerDNS 状态，仅在需要关注时显示。 --}}
    @if ($admin && $server['state'] !== 'ready')
        @php
            [$tone, $title, $text, $action] = match ($server['state']) {
                'installing' => ['info', __('Installing the DNS server'), __('PowerDNS is being installed and started. When it finishes, the waiting zones are published automatically.'), null],
                'missing' => ['warn', __('The DNS server is not installed'), __('Your zones are in the panel but this server does not answer DNS queries yet. Cpx can install and configure PowerDNS.'), __('Install the DNS server')],
                'stopped' => ['crit', __('The DNS server is not answering'), __('PowerDNS is configured but not running. Cpx can check the configuration and restart it.'), __('Repair and start')],
                'failed' => ['crit', __('The DNS server could not be installed'), __('The previous settings were restored.'), __('Try again')],
                default => ['crit', __('The server agent cannot be reached'), __('Check it on the server with "systemctl status cpx-agent".'), null],
            };
        @endphp
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span @class(["absolute inset-y-0 left-0 w-1", "bg-info" => $tone === "info", "bg-warn" => $tone === "warn", "bg-crit" => $tone === "crit"])></span>
            @if ($server['state'] === 'installing')
                <x-icon name="loader-circle" class="animate-spin text-info" />
            @else
                <x-icon name="triangle-alert" @class(["text-warn" => $tone === "warn", "text-crit" => $tone === "crit"]) />
            @endif
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ $title }}</p>
                <p class="mt-0.5 text-[13px] text-muted">{{ $text }}</p>
                @if (! empty($server['error']))
                    <p class="mt-1 font-mono text-[12.5px] break-words text-muted">{{ $server['error'] }}</p>
                @endif
            </div>
            @if ($action)
                <button type="button" wire:click="setupServer" class="flex h-8 items-center gap-2 rounded-md bg-accent px-3 text-[13px] font-medium text-accent-fg hover:brightness-110">
                    {{ $action }}
                </button>
            @endif
        </div>
    @endif

    @if ($foreignSites->isNotEmpty())
        <section class="rounded-xl border border-line bg-surface px-5 py-4 text-[13.5px]">
            <p class="font-medium">{{ __("Some domains are kept in another account's zone") }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __("Their records are in the zones below. Open the site's DNS tab to create a separate zone for the domain and manage its records here.") }}</p>
            <ul class="mt-3 space-y-1.5">
                @foreach ($foreignSites as $row)
                    <li class="flex flex-wrap items-center gap-2 text-[13px]">
                        <span class="font-mono text-fg">{{ $row['site']->domain }}</span>
                        <span class="text-muted">→</span>
                        <span class="font-mono text-fg">{{ $row['zone']->name }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            @if ($admin)
                <button type="button" wire:click="openCreate" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">
                    <x-icon name="plus" />{{ __('Add domain') }}
                </button>
                <button type="button" wire:click="confirmDelete" @disabled($selected === [])
                        class="h-9 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2 disabled:cursor-not-allowed disabled:opacity-40">
                    {{ __('Delete') }}{{ $selected ? ' ('.count($selected).')' : '' }}
                </button>
            @endif
            <div class="ml-auto flex w-full gap-2 sm:w-auto">
                <select wire:model.live="filter" aria-label="{{ __('Status') }}" class="h-9 rounded-md border border-line bg-surface px-2.5 text-[13.5px]">
                    <option value="">{{ __('All') }}</option>
                    <option value="problem">{{ __('With problems') }}</option>
                </select>
                <label class="relative flex-1 sm:w-60 sm:flex-none">
                    <span class="sr-only">{{ __('Search domains') }}</span>
                    <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
                    <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search domains') }}"
                           class="h-9 w-full rounded-md border border-transparent bg-surface-2 pr-3 pl-9 text-[13.5px] outline-none focus:border-accent focus:bg-surface">
                </label>
            </div>
        </div>

        <div class="relative overflow-x-auto">
            <table class="w-full min-w-[860px] text-[13.5px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        @if ($admin)<th class="w-10 py-2.5 pl-5"><span class="sr-only">{{ __('Select') }}</span></th>@endif
                        <th @class(['py-2.5 font-medium', 'px-3' => $admin, 'pr-3 pl-5' => ! $admin])>{{ __('Domain') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Site') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('DNS') }}</th>
                        <th class="px-3 py-2.5 text-right font-medium">{{ __('Entry') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('DNS status') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('DNSSEC') }}</th>
                        <th class="py-2.5 pr-5 pl-3 font-medium">{{ __('Last change') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @forelse ($zones as $zone)
                        <tr wire:key="zone-{{ $zone->id }}" class="hover:bg-surface-2/60">
                            @if ($admin)
                                <td class="py-3 pl-5">
                                    <input type="checkbox" wire:model.live="selected" value="{{ $zone->id }}" aria-label="{{ __('Select :name', ['name' => $zone->name]) }}" class="size-4 accent-accent">
                                </td>
                            @endif
                            <td @class(['py-3 font-mono text-[13px] font-medium', 'px-3' => $admin, 'pr-3 pl-5' => ! $admin])>
                                <a href="{{ route('dns.show', $zone) }}" wire:navigate class="hover:text-accent">{{ $zone->name }}</a>
                            </td>
                            <td class="px-3 py-3 text-muted">
                                @if ($zone->site)
                                    <a href="{{ route('sites.show', $zone->site) }}" wire:navigate class="font-mono text-[13px] hover:text-accent">{{ $zone->site->domain }}</a>
                                @else
                                    {{ __('DNS only') }}
                                @endif
                            </td>
                            <td class="px-3 py-3 whitespace-nowrap">
                                @if ($zone->atCloudflare())
                                    <span class="inline-flex items-center gap-1.5"><x-icon name="cloud" class="size-3.5 text-[#f38020]" />{{ __('Cloudflare') }}@if ($admin && $zone->cloudflareAccount)<span class="text-muted">· {{ $zone->cloudflareAccount->name }}</span>@endif</span>
                                    @if ($zone->cloudflareStatus() === 'pending')
                                        <span class="ml-1 rounded-full bg-warn-soft px-2 py-0.5 text-2xs font-medium text-warn">{{ __('Waiting for name servers') }}</span>
                                    @endif
                                @else
                                    <span class="text-muted">{{ __('This server') }}</span>
                                @endif
                            </td>
                            <td class="num px-3 py-3 text-right">{{ $zone->records_count }}</td>
                            <td class="px-3 py-3">
                                <x-status-badge :status="$zone->status" :title="$zone->last_error" :label="$zone->atCloudflare() && $zone->status === \App\Enums\ZoneStatus::Active ? __('At Cloudflare') : null" />
                            </td>
                            @php $signed = $zone->atCloudflare() ? in_array($zone->cloudflare_info['dnssec']['status'] ?? null, ['active', 'pending'], true) : $zone->dnssec; @endphp
                            <td @class(['px-3 py-3', 'text-muted' => ! $signed])>{{ $signed ? __('On') : __('Off') }}</td>
                            <td class="num py-3 pr-5 pl-3 whitespace-nowrap text-muted">{{ \App\Support\When::dateTime($zone->updated_at) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $admin ? 8 : 7 }}" class="px-5 py-12 text-center">
                                @if ($search !== '' || $filter !== '')
                                    <p class="text-muted">{{ __('No domains match your search.') }}</p>
                                @else
                                    <p class="font-medium">{{ __('No domains yet') }}</p>
                                    <p class="mt-1 text-[13px] text-muted">{{ __('When you add a site, its DNS zone opens automatically. You can also add a domain to host only its DNS.') }}</p>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($zones->total() > 0)
            <div class="num flex items-center gap-3 border-t border-line px-5 py-3 text-2xs text-muted">
                <span>{{ __(':zones–:zones2 of :zones3 domains', ['zones' => $zones->firstItem(), 'zones2' => $zones->lastItem(), 'zones3' => $zones->total()]) }}</span>
                @if ($zones->hasPages())
                    <span class="ml-auto flex items-center gap-1">
                        <button type="button" wire:click="previousPage" @disabled($zones->onFirstPage()) class="h-7 rounded-md border border-line px-2.5 text-[12.5px] text-fg hover:bg-surface-2 disabled:opacity-40">{{ __('Previous') }}</button>
                        <span class="px-2">{{ __('Page :zones of :zones2', ['zones' => $zones->currentPage(), 'zones2' => $zones->lastPage()]) }}</span>
                        <button type="button" wire:click="nextPage" @disabled(! $zones->hasMorePages()) class="h-7 rounded-md border border-line px-2.5 text-[12.5px] text-fg hover:bg-surface-2 disabled:opacity-40">{{ __('Next') }}</button>
                    </span>
                @endif
            </div>
        @endif
    </section>

    {{-- 添加域名 --}}
    <x-modal :title="__('Add domain')" show="creating">
        <form wire:submit="create">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Add domain') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <div>
                    <label for="domain" class="mb-1.5 block">{{ __('Domain') }}</label>
                    <input id="domain" wire:model="domain" required placeholder="{{ __('example.com') }}" autocomplete="off" spellcheck="false"
                           class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('domain') ? 'border-crit' : 'border-line' }}">
                    @error('domain') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="start" class="mb-1.5 block">{{ __('Starting records') }}</label>
                    <select id="start" wire:model="start" class="h-9 w-full rounded-md border border-line bg-surface px-2.5">
                        <option value="template">{{ __('Server template (A, AAAA, www and name servers)') }}</option>
                        <option value="empty">{{ __('Empty zone (NS and SOA only)') }}</option>
                    </select>
                    <p class="mt-1.5 text-2xs text-muted">{{ __('When sites use this domain, the zone is linked automatically.') }}</p>
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('creating', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="create" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Add') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 删除确认 --}}
    <x-modal :title="__('Delete DNS zones')" show="confirmingDelete" size="max-w-md">
        <div class="p-5 text-[13.5px]">
            <p class="font-semibold">{{ __('Delete the selected DNS zones?') }}</p>
            <p class="mt-1 text-[13px] text-muted">
                <x-t text="The DNS zone and all records of :selected_zones are deleted; the sites and mail on these domains become unreachable unless their DNS is hosted elsewhere."><x-slot:selected_zones><span class="font-mono">{{ $selectedZones->pluck('name')->join(', ') }}</span></x-slot:selected_zones></x-t>
            </p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('confirmingDelete', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="deleteSelected" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Delete') }}</button>
            </div>
        </div>
    </x-modal>
</div>
