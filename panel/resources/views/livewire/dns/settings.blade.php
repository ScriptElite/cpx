@php
    use App\Support\DnsRecords;
    $ttlChoices = DnsRecords::TTLS;
    if (! isset($ttlChoices[$defaultTtl])) {
        $ttlChoices = [$defaultTtl => DnsRecords::ttlLabel($defaultTtl)] + $ttlChoices;
    }
    $field = 'h-9 w-full rounded-md border bg-surface px-3 outline-none focus:border-accent';
@endphp
<div class="space-y-6">
    <div>
        <nav class="flex items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
            <a href="{{ route('dns.index') }}" wire:navigate class="flex items-center gap-1 hover:text-accent"><x-icon name="arrow-left" class="size-3.5" />{{ __('Domains & DNS') }}</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <span class="text-fg">{{ __('Server DNS settings') }}</span>
        </nav>
        <h1 class="mt-2 text-[22px] font-semibold tracking-tight">{{ __('Server DNS settings') }}</h1>
        <p class="mt-1 text-[13px] text-muted">{{ __('Set which name servers, addresses and records new domains get. Existing zones keep their own records.') }}</p>
    </div>

    <section class="rounded-xl border border-line bg-surface">
        <form wire:submit="save" class="max-w-3xl px-5 py-5 text-[13.5px]">
            <h2 class="text-[14.5px] font-semibold">{{ __('Name servers and addresses') }}</h2>
            <div class="mt-2 divide-y divide-line">
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <label for="nameservers" class="sm:pt-2">{{ __('Name servers') }}</label>
                    <div>
                        <input id="nameservers" wire:model.blur="nameservers" placeholder="{{ __('ns1.example.net, ns2.example.net') }}" spellcheck="false" autocomplete="off"
                               class="{{ $field }} font-mono text-[13px] sm:w-96 {{ $errors->has('nameservers') ? 'border-crit' : 'border-line' }}">
                        @error('nameservers')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">
                                <x-t text="If left empty, each domain uses its own name servers, for example :n; Cpx adds A records pointing these names to this server. Enter the same names as name servers at your domain registrar."><x-slot:n><span class="font-mono">{{ collect($example)->map(fn ($n) => rtrim($n, '.'))->join(', ') }}</span></x-slot:n></x-t>
                            </p>
                        @enderror
                        <label class="mt-2 flex items-center gap-2 text-[13px]">
                            <input type="checkbox" wire:model="applyToZones" class="size-4 accent-accent">
                            {{ __('Also apply the change to existing zones that use the old name servers') }}
                        </label>
                    </div>
                </div>
                @if ($nameserverIps !== [])
                    <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <span class="sm:pt-2">{{ __('Name server IP addresses') }}</span>
                        <div class="space-y-2">
                            @foreach ($nameserverIps as $i => $row)
                                <div wire:key="ns-ip-{{ $row['host'] }}">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <label for="ns-ip-{{ $i }}" class="w-full truncate font-mono text-[13px] sm:w-56">{{ $row['host'] }}</label>
                                        <input id="ns-ip-{{ $i }}" wire:model="nameserverIps.{{ $i }}.ip" placeholder="{{ $ipv4 }}" spellcheck="false" autocomplete="off"
                                               class="{{ $field }} font-mono text-[13px] sm:w-44 {{ $errors->has('nameserverIps.'.$i.'.ip') ? 'border-crit' : 'border-line' }}">
                                    </div>
                                    @error('nameserverIps.'.$i.'.ip')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@enderror
                                </div>
                            @endforeach
                            <p class="text-2xs text-muted">{{ __('A name server left empty points at this server\'s IPv4 address. For a name server on another server, or on this server\'s second IP address, enter that address; its A record in its zone here moves there too.') }}</p>
                        </div>
                    </div>
                @endif
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <label for="ipv4" class="sm:pt-2">{{ __('Server IPv4 address') }}</label>
                    <div>
                        <input id="ipv4" wire:model="ipv4" list="ipv4-found" spellcheck="false" autocomplete="off" class="{{ $field }} font-mono text-[13px] sm:w-64 {{ $errors->has('ipv4') ? 'border-crit' : 'border-line' }}">
                        <datalist id="ipv4-found">@foreach ($detected['ipv4'] as $ip)<option value="{{ $ip }}">@endforeach</datalist>
                        @error('ipv4') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @else <p class="mt-1.5 text-2xs text-muted"><x-t text="A records in new zones (:part) point to this address."><x-slot:part><span class="font-mono">&lt;ip4&gt;</span></x-slot:part></x-t></p> @enderror
                    </div>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <label for="ipv6" class="sm:pt-2">{{ __('Server IPv6 address') }}</label>
                    <div>
                        <input id="ipv6" wire:model="ipv6" list="ipv6-found" spellcheck="false" autocomplete="off" placeholder="{{ __('None') }}" class="{{ $field }} font-mono text-[13px] sm:w-80 {{ $errors->has('ipv6') ? 'border-crit' : 'border-line' }}">
                        <datalist id="ipv6-found">@foreach ($detected['ipv6'] as $ip)<option value="{{ $ip }}">@endforeach</datalist>
                        @error('ipv6') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @else <p class="mt-1.5 text-2xs text-muted">{{ __('If empty, no AAAA record is added to new zones.') }}</p> @enderror
                    </div>
                </div>
                <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <label for="defaultTtl">{{ __('Default TTL') }}</label>
                    <select id="defaultTtl" wire:model.number="defaultTtl" class="h-9 w-full rounded-md border border-line bg-surface px-2.5 sm:w-64">
                        @foreach ($ttlChoices as $seconds => $label)
                            <option value="{{ $seconds }}">{{ $label }} ({{ $seconds }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <span>{{ __('DNS server') }}</span>
                    <p>
                        @if (($server['state'] ?? null) === 'ready')
                            PowerDNS {{ $server['version'] ?? '' }} · <span class="text-ok">{{ __('running') }}</span>
                        @else
                            <x-t text="Status and setup are on the :link page."><x-slot:link><a href="{{ route('dns.index') }}" wire:navigate class="text-accent hover:underline">{{ __('Domains & DNS') }}</a></x-slot:link></x-t>
                        @endif
                    </p>
                </div>
            </div>
            <details class="mt-2" @if ($errors->hasAny(['hostmaster', 'refresh', 'retry', 'expire', 'minimum'])) open @endif>
                <summary class="cursor-pointer py-2 text-[13px] text-accent">{{ __('Advanced (SOA defaults)') }}</summary>
                <div class="divide-y divide-line">
                    <div class="grid items-center gap-2 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <label for="hostmaster">{{ __('Administrator email') }}</label>
                        <div>
                            <input id="hostmaster" wire:model="hostmaster" placeholder="{{ __('hostmaster@<domain>') }}" spellcheck="false" class="{{ $field }} font-mono text-[13px] sm:w-80 {{ $errors->has('hostmaster') ? 'border-crit' : 'border-line' }}">
                            @error('hostmaster') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                        </div>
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
            <div class="mt-5">
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
            </div>
        </form>
    </section>

    @php
        $sec = $secondaryState;
        $catalog = $sec['catalog'] ?? '';
        $primary = $ipv4 !== '' ? $ipv4 : ($detected['ipv4'][0] ?? '203.0.113.10');
    @endphp
    <section id="secondaries" class="rounded-xl border border-line bg-surface">
        <form wire:submit="saveSecondaries" class="max-w-3xl px-5 py-5 text-[13.5px]">
            <h2 class="text-[14.5px] font-semibold">{{ __('Secondary name servers') }}</h2>
            <p class="mt-1 text-[13px] text-muted">{{ __('Your zones are copied to another DNS server too; if this server cannot answer, your domains keep resolving from the second one.') }}</p>
            @if ($sec === null)
                <p class="mt-4 rounded-lg bg-surface-2 px-3 py-2 text-[13px]">
                    <x-t text="The DNS server is not running or not installed. Its status and setup are on the :link page."><x-slot:link><a href="{{ route('dns.index') }}" wire:navigate class="text-accent hover:underline">{{ __('Domains & DNS') }}</a></x-slot:link></x-t>
                </p>
            @else
                <div class="mt-2 divide-y divide-line">
                    <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <label for="secondaries-field" class="sm:pt-2">{{ __('Secondary servers\' addresses') }}</label>
                        <div>
                            <textarea id="secondaries-field" wire:model="secondaries" rows="3" spellcheck="false" placeholder="192.0.2.53&#10;2001:db8::53"
                                      class="w-full rounded-md border bg-surface px-3 py-2 font-mono text-[13px] outline-none focus:border-accent sm:w-80 {{ $errors->has('secondaries') ? 'border-crit' : 'border-line' }}"></textarea>
                            @error('secondaries')
                                <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                            @else
                                <p class="mt-1.5 text-2xs text-muted">{{ __('One IP address or network per line. Only these can transfer the zones (AXFR); single addresses are told about every change at once (NOTIFY), networks check at the SOA refresh time. Empty means no zone is transferred. Saving restarts the DNS server for a second or two.') }}</p>
                            @enderror
                        </div>
                    </div>
                    @if ($sec['addresses'] !== [])
                        <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <span>{{ __('Status') }}</span>
                            <p>
                                <span class="text-ok">{{ trans_choice(':count zone can be transferred|:count zones can be transferred', $sec['zones']) }}</span>
                                @if ($sec['notify'] !== [])
                                    <span class="text-muted">· {{ __('notify:') }}</span> <span class="font-mono text-[13px]">{{ implode(', ', $sec['notify']) }}</span>
                                @endif
                            </p>
                        </div>
                        <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <span>{{ __('Catalog zone') }}</span>
                            <div>
                                <span class="font-mono text-[13px] break-all">{{ $catalog }}</span>
                                <p class="mt-1 text-2xs text-muted">{{ __('The list of all your domains (RFC 9432). A secondary that reads this zone adds new domains by itself within a minute, and removes deleted ones.') }}</p>
                            </div>
                        </div>
                    @endif
                    <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <span>{{ __('Primary server address') }}</span>
                        <p><span class="font-mono text-[13px]">{{ $primary }}</span> <span class="text-2xs text-muted">{{ __('Tell the secondary server to fetch the zones from here.') }}</span></p>
                    </div>
                </div>
                <details class="mt-2">
                    <summary class="cursor-pointer py-2 text-[13px] text-accent">{{ __('How do I set up the secondary server?') }}</summary>
                    <ol class="mt-1 list-decimal space-y-3 pl-5 text-[13px]">
                        <li>{{ __('Enter the secondary server\'s address above and save.') }}</li>
                        @if ($catalog === '')
                            <li>{{ __('Once saved, BIND and PowerDNS settings prepared for this server show here.') }}</li>
                        @else
                        <li>
                            {{ __('BIND 9.18 or newer: add the following to the options block in named.conf.options and to named.conf.local, then reload BIND. The zones, and those added later, arrive by themselves.') }}
                            <pre class="scroll-thin mt-1.5 overflow-x-auto rounded-md bg-surface-2 p-3 font-mono text-[12px] leading-5">// {{ __('named.conf.options, inside the options block') }}
catalog-zones {
    zone "{{ $catalog }}" default-primaries { {{ $primary }}; };
};

// named.conf.local
zone "{{ $catalog }}" {
    type secondary;
    file "/var/cache/bind/{{ $catalog }}.db";
    primaries { {{ $primary }}; };
};</pre>
                        </li>
                        <li>
                            {{ __('PowerDNS 4.7 or newer: set secondary=yes, then run these two commands. Another Cpx server cannot be a secondary yet.') }}
                            <pre class="scroll-thin mt-1.5 overflow-x-auto rounded-md bg-surface-2 p-3 font-mono text-[12px] leading-5">pdnsutil create-secondary-zone {{ $catalog }} {{ $primary }}
pdnsutil set-kind {{ $catalog }} consumer</pre>
                        </li>
                        @endif
                        <li>{{ __('On a secondary DNS service without catalog zones, add each domain as a secondary zone with the address above as its primary; new domains have to be added there too.') }}</li>
                        <li>{{ __('Add the secondary server\'s name to the domains\' NS records and to the name servers at the registrar; only listed name servers get queries.') }}</li>
                    </ol>
                </details>
                <div class="mt-5">
                    <button type="submit" wire:loading.attr="disabled" wire:target="saveSecondaries" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110 disabled:opacity-60">
                        <x-icon name="loader-circle" class="animate-spin" wire:loading wire:target="saveSecondaries" />{{ __('Save and apply') }}
                    </button>
                </div>
            @endif
        </form>
    </section>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            <h2 class="mr-auto text-[14.5px] font-semibold">{{ __('Record template for new domains') }}</h2>
            <button type="button" wire:click="restoreDefaults" class="h-9 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Restore default') }}</button>
            <button type="button" wire:click="openAdd" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">
                <x-icon name="plus" />{{ __('Add record') }}
            </button>
        </div>
        <div class="relative overflow-x-auto">
            <table class="w-full min-w-[640px] table-fixed text-[13.5px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="w-[30%] py-2.5 pr-3 pl-5 font-medium">{{ __('Host') }}</th>
                        <th class="w-20 px-3 py-2.5 font-medium">{{ __('Type') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Value') }}</th>
                        <th class="w-24 px-3 py-2.5 font-medium">{{ __('TTL') }}</th>
                        <th class="w-32 px-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr class="text-muted">
                        <td class="py-3 pr-3 pl-5 font-mono text-[13px]">&lt;domain&gt;</td>
                        <td class="px-3 py-3"><span class="rounded border border-line bg-surface-2 px-2 py-0.5 font-mono text-2xs font-medium">NS</span></td>
                        <td class="truncate px-3 py-3 text-[13px]">{{ __('From the name server setting') }}</td>
                        <td class="px-3 py-3">—</td>
                        <td></td>
                    </tr>
                    @forelse ($rows as $i => $row)
                        <tr wire:key="tpl-{{ $i }}-{{ md5(json_encode($row)) }}" class="hover:bg-surface-2/60">
                            <td class="truncate py-3 pr-3 pl-5 font-mono text-[13px]">{{ $row['name'] === '@' ? '<domain>' : $row['name'].'.<domain>' }}</td>
                            <td class="px-3 py-3"><span class="rounded border border-line bg-surface-2 px-2 py-0.5 font-mono text-2xs font-medium">{{ $row['type'] }}</span></td>
                            <td class="px-3 py-3"><span class="block truncate font-mono text-[13px]" title="{{ $row['content'] }}">@if (($row['priority'] ?? null) !== null)<span class="text-muted">{{ $row['priority'] }}</span> @endif{{ $row['content'] }}</span></td>
                            <td class="num px-3 py-3 text-muted">{{ isset($row['ttl']) ? DnsRecords::ttlLabel($row['ttl']) : __('Default') }}</td>
                            <td class="px-3 py-3 text-right whitespace-nowrap">
                                <button type="button" wire:click="openEdit({{ $i }})" class="text-[13px] text-muted hover:text-fg">{{ __('Edit') }}</button>
                                <button type="button" wire:click="deleteRow({{ $i }})" class="ml-3 text-[13px] text-muted hover:text-crit">{{ __('Delete') }}</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-5 py-6 text-center text-muted">{{ __('The template has no records besides NS; new zones open with name servers only.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="border-t border-line px-5 py-3 text-2xs text-muted">
            <x-t text=":part is replaced with the domain, :part2 and :part3 with the server addresses above; a line whose address is empty is skipped. Email records (MX, SPF, DKIM, DMARC) come with the email feature."><x-slot:part><span class="font-mono">&lt;domain&gt;</span></x-slot:part><x-slot:part2><span class="font-mono">&lt;ip4&gt;</span></x-slot:part2><x-slot:part3><span class="font-mono">&lt;ip6&gt;</span></x-slot:part3></x-t>
        </p>
    </section>

    @include('livewire.dns.record-modal', ['suffix' => '.<domain>'])
</div>
