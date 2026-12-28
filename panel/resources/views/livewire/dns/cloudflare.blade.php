@php
    $field = 'h-9 w-full rounded-md border bg-surface px-3 outline-none focus:border-accent';
    $readOnly = auth()->user()->isReadOnly();
@endphp
<div class="space-y-6">
    <div>
        <nav class="flex items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
            <a href="{{ route('dns.index') }}" wire:navigate class="flex items-center gap-1 hover:text-accent"><x-icon name="arrow-left" class="size-3.5" />{{ __('Domains & DNS') }}</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <span class="text-fg">{{ __('Cloudflare') }}</span>
        </nav>
        <h1 class="mt-2 text-[22px] font-semibold tracking-tight">{{ __('Cloudflare') }}</h1>
        <p class="mt-1 text-[13px] text-muted">{{ __('Records of domains whose DNS is at Cloudflare are managed in Cpx and written to Cloudflare. Connect an API token for each account.') }}</p>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3.5">
            <h2 class="mr-auto text-[14.5px] font-semibold">{{ __('Accounts') }}</h2>
            @unless ($readOnly)
                <button type="button" wire:click="connect" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">
                    <x-icon name="plus" />{{ __('Connect account') }}
                </button>
            @endunless
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[760px] text-[13.5px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Name') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Cloudflare account') }}</th>
                        <th class="px-3 py-2.5 text-right font-medium">{{ __('Domains') }}</th>
                        <th class="px-3 py-2.5 text-right font-medium">{{ __('On this server') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Permissions') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Status') }}</th>
                        <th class="py-2.5 pr-5 pl-3"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @forelse ($accounts as $a)
                        <tr wire:key="cf-{{ $a->id }}">
                            <td class="py-3 pr-3 pl-5 font-medium">{!! e($a->name) !!}</td>
                            <td class="px-3 py-3 text-muted">{!! e($a->account_name ?? '—') !!}</td>
                            <td class="num px-3 py-3 text-right">{{ $a->zones_count }}</td>
                            <td class="num px-3 py-3 text-right">{{ $a->panel_zones }}</td>
                            <td class="px-3 py-3 text-muted">{{ $a->status === \App\Models\CloudflareAccount::OK && $a->abilities() !== [] ? implode(' · ', $a->abilities()) : '—' }}</td>
                            <td class="px-3 py-3">
                                @if ($a->status === \App\Models\CloudflareAccount::OK)
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-ok-soft px-2 py-0.5 text-2xs font-medium text-ok"><span class="size-1.5 rounded-full bg-ok"></span>{{ __('Connected') }}</span>
                                @else
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-crit-soft px-2 py-0.5 text-2xs font-medium text-crit" title="{{ $a->last_error }}"><span class="size-1.5 rounded-full bg-crit"></span>{{ __('Token invalid') }}</span>
                                @endif
                            </td>
                            <td class="py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                @unless ($readOnly)
                                    <span class="inline-flex items-center gap-3 text-[13px]">
                                        <button type="button" wire:click="refresh({{ $a->id }})" class="text-muted hover:text-accent">{{ __('Check') }}</button>
                                        <button type="button" wire:click="edit({{ $a->id }})" @class(['hover:text-accent', 'text-accent' => $a->status !== \App\Models\CloudflareAccount::OK, 'text-muted' => $a->status === \App\Models\CloudflareAccount::OK])>{{ $a->status === \App\Models\CloudflareAccount::OK ? __('Edit') : __('Renew token') }}</button>
                                        <button type="button" wire:click="remove({{ $a->id }})" class="text-muted hover:text-crit">{{ __('Remove') }}</button>
                                    </span>
                                @endunless
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-5 py-12 text-center">
                                <p class="font-medium">{{ __('No Cloudflare account connected yet') }}</p>
                                <p class="mt-1 text-[13px] text-muted">{{ __('Once an account is connected, "Add site" looks for the domain there and writes the records to Cloudflare.') }}</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="rounded-xl border border-line bg-surface">
        <form wire:submit="saveDefaults" class="max-w-3xl px-5 py-5 text-[13.5px]">
            <h2 class="text-[14.5px] font-semibold">{{ __('Defaults') }}</h2>
            <div class="mt-2 divide-y divide-line">
                <fieldset class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <legend class="contents"><span class="sm:pt-0.5">{{ __('Cloudflare proxy') }}</span></legend>
                    <div class="space-y-2.5">
                        <label class="flex items-start gap-2.5">
                            <input type="radio" wire:model="proxySites" value="1" @checked($proxySites) class="mt-0.5 size-4 accent-accent">
                            <span><span class="block">{{ __('Site addresses through the proxy') }}</span>
                                <span class="block text-2xs text-muted">{{ __('The domain and www open with the orange cloud; mail, webmail, FTP and panel addresses always stay DNS only.') }}</span></span>
                        </label>
                        <label class="flex items-start gap-2.5">
                            <input type="radio" wire:model="proxySites" value="0" @checked(! $proxySites) class="mt-0.5 size-4 accent-accent">
                            <span><span class="block">{{ __('None through the proxy') }}</span>
                                <span class="block text-2xs text-muted">{{ __('Records are written with the grey cloud; you turn the proxy on per record.') }}</span></span>
                        </label>
                    </div>
                </fieldset>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <span>{{ __('SSL mode') }}</span>
                    <label class="flex items-start gap-2.5">
                        <input type="checkbox" wire:model="strictSsl" class="mt-0.5 size-4 accent-accent">
                        <span><span class="block">{{ __('Set Cloudflare\'s SSL mode to Full (strict)') }}</span>
                            <span class="block text-2xs text-muted">{{ __('Cpx gets the site\'s certificate from Let\'s Encrypt, then the mode is set to Full (strict). Flexible mode loops forever with Cpx\'s HTTPS redirect.') }}</span></span>
                    </label>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <span>{{ __('Laravel deployment') }}</span>
                    <label class="flex items-start gap-2.5">
                        <input type="checkbox" wire:model="purgeAfterDeploy" class="mt-0.5 size-4 accent-accent">
                        <span><span class="block">{{ __('Purge Cloudflare\'s cache after a deployment') }}</span>
                            <span class="block text-2xs text-muted">{{ __('Only that site\'s addresses are purged. When off, purge by hand on Site → Caching and speed.') }}</span></span>
                    </label>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <span>{{ __('Visitor\'s real IP') }}</span>
                    <div>
                        <p class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-ok-soft px-2 py-0.5 text-2xs font-medium text-ok"><span class="size-1.5 rounded-full bg-ok"></span>{{ __('On') }}</span>
                            {{ __('Requests coming through Cloudflare use the visitor\'s address.') }}
                        </p>
                        <p class="mt-1.5 text-2xs text-muted">
                            <x-t text="Logs, statistics, firewall blocks, the WAF and Laravel's :ip see the real visitor. Cloudflare's addresses are never blocked. The address list is updated weekly (last: :when)."><x-slot:ip><span class="font-mono">request()->ip()</span></x-slot:ip><x-slot:when>{{ $ipsUpdated ? \App\Support\When::date(\Illuminate\Support\Carbon::parse($ipsUpdated)) : __('not yet') }}</x-slot:when></x-t>
                        </p>
                    </div>
                </div>
            </div>
            @unless ($readOnly)
                <button type="submit" class="mt-3 h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
            @endunless
        </form>
    </section>

    {{-- 连接账户 / 编辑 --}}
    <x-modal :title="$accountId ? __('Edit Cloudflare account') : __('Connect a Cloudflare account')" show="editing" size="max-w-xl">
        <form wire:submit="save" class="flex max-h-[calc(100vh-2rem)] flex-col">
            <h2 class="flex h-12 shrink-0 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $accountId ? __('Edit Cloudflare account') : __('Connect a Cloudflare account') }}</h2>
            <div class="space-y-4 overflow-y-auto p-5 text-[13.5px]">
                <div>
                    <label for="cf-name" class="mb-1.5 block">{{ __('Name') }}</label>
                    <input id="cf-name" wire:model="name" required maxlength="60" placeholder="{{ __('For example the company\'s name') }}" autocomplete="off"
                           class="{{ $field }} {{ $errors->has('name') ? 'border-crit' : 'border-line' }}">
                    @error('name') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="cf-token" class="mb-1.5 block">{{ __('API key') }}</label>
                    <input id="cf-token" type="password" wire:model.blur="token" @required(! $accountId) autocomplete="off" spellcheck="false"
                           placeholder="{{ $accountId ? __('Paste a new token to change it') : '' }}"
                           class="{{ $field }} font-mono text-[13px] {{ $errors->has('token') ? 'border-crit' : 'border-line' }}">
                    @error('token')
                        <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                    @enderror
                    <p class="mt-1.5 text-2xs text-muted">{{ __('Cloudflare → My Profile → API Tokens → Create Token → the "Edit zone DNS" template, Zone Resources: All zones. For more, also add these permissions: Zone Settings: Edit (SSL mode), Cache Purge: Purge, Zone: Edit (adding new domains), Account Settings: Read. Stored encrypted and never shown again.') }}</p>
                </div>
                @if ($checked !== null)
                    <div class="rounded-md border border-line">
                        <p class="border-b border-line px-3.5 py-2.5 font-medium">{{ __('Token checked') }}</p>
                        <ul class="space-y-2.5 px-3.5 py-3">
                            <li class="flex items-start gap-2.5">
                                <x-icon name="circle-check" class="mt-0.5 text-ok" />
                                <span><span class="block">{{ __('Token valid') }}</span>@if ($checked['account'])<span class="block text-2xs text-muted">{{ $checked['account'] }}</span>@endif</span>
                            </li>
                            @foreach (\App\Models\CloudflareAccount::CHECKS as $key => $label)
                                @php $ok = $checked['checks'][$key] ?? false; @endphp
                                <li class="flex items-start gap-2.5">
                                    <x-icon :name="$ok ? 'circle-check' : 'circle-x'" @class(['mt-0.5', 'text-ok' => $ok, 'text-muted' => ! $ok]) />
                                    <span>
                                        <span class="block">{{ __($label) }}</span>
                                        <span class="block text-2xs text-muted">
                                            @switch($key)
                                                @case('dns') {{ $ok ? trans_choice('{1} One domain visible|[2,*] :count domains visible', $checked['zones'], ['count' => $checked['zones']]) : __('The token sees no domains; check its Zone Resources setting.') }} @break
                                                @case('ssl') {{ $ok ? __('The SSL mode can be read; setting Full (strict) needs Zone Settings: Edit.') : __('Missing: you set the SSL mode to Full (strict) at Cloudflare by hand.') }} @break
                                                @default {{ $ok ? __('Account visible; with the Zone: Edit permission, domains not at Cloudflare can be added.') : __('Missing: Cpx cannot add a domain that is not at Cloudflare; you add it at Cloudflare first.') }}
                                            @endswitch
                                        </span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
            <div class="flex shrink-0 items-center justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="test" wire:loading.attr="disabled" wire:target="test" class="mr-auto h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2 disabled:opacity-40">{{ __('Check token') }}</button>
                <button type="button" wire:click="$set('editing', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="save"
                        class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ $accountId ? __('Save') : __('Link') }}</button>
            </div>
        </form>
    </x-modal>
</div>
