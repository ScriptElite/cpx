<div class="space-y-6">
    <x-site-header :site="$site" active="domains" :tool="__('DNS records')" />
    @include('livewire.sites.partials.domains-nav', ['current' => 'dns'])

    @if ($zone)
        @php $nameservers = $zone->nameservers(); @endphp
        <p class="text-[13px] text-muted">
            @if ($zone->name !== $site->domain)
                <x-t text="This site's records live in its parent domain's zone: :zone."><x-slot:zone><span class="font-mono text-fg">{{ $zone->name }}</span></x-slot:zone></x-t>
            @else
                <x-t text="Records of the :zone zone. Changes are published at once."><x-slot:zone><span class="font-mono text-fg">{{ $zone->name }}</span></x-slot:zone></x-t>
            @endif
            @if ($nameservers)
                {{ __('Name servers:') }}
                @foreach ($nameservers as $ns)
                    <span class="font-mono text-fg">{{ rtrim($ns, '.') }}</span>{{ $loop->last ? '' : ',' }}
                @endforeach
            @endif
        </p>
        @livewire('dns.zone-show', ['zone' => $zone->id, 'siteId' => $site->id], key('zone-'.$zone->id))
    @elseif ($foreignZone)
        <section class="min-w-0 rounded-xl border border-line bg-surface">
            <div class="px-5 py-5">
                <h1 class="text-[16px] font-semibold">{{ __("Manage this subdomain's DNS here") }}</h1>
                <p class="mt-1.5 text-[13.5px] text-muted">
                    <x-t text=":domain is a subdomain of :zone, which belongs to another account. Create a separate zone for it and the parent domain will delegate it here with NS records; from then on its records are yours to manage, and you can point them anywhere you like.">
                        <x-slot:domain><span class="font-mono text-fg">{{ $site->domain }}</span></x-slot:domain>
                        <x-slot:zone><span class="font-mono text-fg">{{ $foreignZone->name }}</span></x-slot:zone>
                    </x-t>
                </p>
                <button type="button" wire:click="createOwnZone" wire:loading.attr="disabled" class="mt-5 flex h-9 items-center gap-2 rounded-md bg-accent px-4 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-60">
                    <x-icon name="plus" />{{ __('Create a separate DNS zone for this domain') }}
                </button>
            </div>
            @if ($foreignRecords)
                <div class="border-t border-line">
                    <h2 class="px-5 pt-4 text-[13.5px] font-semibold">{{ __('Current records of this site') }}</h2>
                    <div class="relative overflow-x-auto">
                        <table class="mt-2 w-full text-[13.5px] sm:min-w-[520px]">
                            <thead>
                                <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                                    <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Name') }}</th>
                                    <th class="px-3 py-2.5 font-medium">{{ __('Type') }}</th>
                                    <th class="px-3 py-2.5 pr-5 font-medium">{{ __('Value') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-line">
                                @foreach ($foreignRecords as [$name, $type, $value])
                                    <tr>
                                        <td class="py-2.5 pr-3 pl-5 font-mono text-[13px] break-all">{{ $name }}</td>
                                        <td class="px-3 py-2.5"><span class="rounded bg-surface-2 px-1.5 py-0.5 font-mono text-[12px]">{{ $type }}</span></td>
                                        <td class="px-3 py-2.5 pr-5 font-mono text-[13px] break-all">{{ $value }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @else
                <p class="border-t border-line px-5 py-4 text-[13.5px] text-muted">{{ __("This site's records are not in that zone yet.") }}</p>
            @endif
        </section>
    @else
        <section class="min-w-0 rounded-xl border border-line bg-surface">
            <div class="mx-auto flex max-w-xl flex-col items-center px-6 py-10 text-center">
                <span class="grid size-12 place-items-center rounded-xl bg-surface-2 text-muted"><x-icon name="network" class="size-6" /></span>
                <h1 class="mt-4 text-[16px] font-semibold">{{ __('This domain\'s DNS is not kept on this server') }}</h1>
                <p class="mt-1.5 text-[13.5px] text-muted"><x-t text="The records of :domain are managed elsewhere (where you registered the domain, or a service such as Cloudflare). The records below are all it needs there; you can also move its DNS to Cpx."><x-slot:domain><span class="font-mono text-fg">{{ $site->domain }}</span></x-slot:domain></x-t></p>
                <button type="button" wire:click="createZone" wire:loading.attr="disabled" class="mt-5 flex h-9 items-center gap-2 rounded-md bg-accent px-4 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-60">
                    <x-icon name="plus" />{{ __('Create DNS zone') }}
                </button>
                <p class="mt-3 text-[12.5px] text-muted">{{ __('The zone is created with the site, email and SSL records. For it to take effect, point the domain\'s nameservers to this server.') }}</p>
            </div>
            @if ($needed)
                <div class="border-t border-line">
                    <h2 class="px-5 pt-4 text-[13.5px] font-semibold">{{ __('Records the site needs to open') }}</h2>
                    <div class="relative overflow-x-auto">
                        <table class="mt-2 w-full text-[13.5px] sm:min-w-[520px]">
                            <thead>
                                <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                                    <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Name') }}</th>
                                    <th class="px-3 py-2.5 font-medium">{{ __('Type') }}</th>
                                    <th class="px-3 py-2.5 pr-5 font-medium">{{ __('Value') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-line">
                                @foreach ($needed as [$name, $type, $value])
                                    <tr>
                                        <td class="py-2.5 pr-3 pl-5 font-mono text-[13px] break-all">{{ $name }}</td>
                                        <td class="px-3 py-2.5"><span class="rounded bg-surface-2 px-1.5 py-0.5 font-mono text-[12px]">{{ $type }}</span></td>
                                        <td class="px-3 py-2.5 pr-5 font-mono text-[13px] break-all">{{ $value }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </section>
    @endif
</div>
