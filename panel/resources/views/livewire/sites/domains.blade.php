@php
    use App\Livewire\Sites\SiteDomainList;
    use App\Models\SiteRedirect;
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $scheme = $site->hasHttps() ? 'https' : 'http';
    $siteDir = $site->document_root ? dirname($site->document_root) : '/home/'.$site->systemUser->name.'/web/'.$site->domain;
    $zoneLink = function (string $name) use ($zones) {
        $zone = $zones->holding($name);
        return $zone && auth()->user()->allows('dns') ? $zone : null;
    };
@endphp
<div class="space-y-6">
    @if (collect($site->hostnames())->contains(fn ($n) => $state($n)['badge']->isBusy()))
        <div wire:poll.4s hidden></div>
    @endif

    <div>
        <x-site-header :site="$site" active="domains" :tool="__('Domains')" />
        <div class="mt-6">@include('livewire.sites.partials.domains-nav', ['current' => 'names'])</div>
        <h1 class="mt-5 text-[18px] font-semibold tracking-tight">{{ __('Domains') }}</h1>
        <p class="mt-1 text-[13px] text-muted">
            <x-t text="Other names the :domain site answers to. For each new name a DNS record is written automatically if its zone is on this server; once its DNS points to this server, it is added to the site's Let's Encrypt certificate."><x-slot:domain><span class="font-mono text-fg">{{ $site->domain }}</span></x-slot:domain></x-t>
        </p>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
            @foreach (SiteDomainList::TABS as $key => $label)
                <button type="button" role="tab" wire:click="switchTab('{{ $key }}')" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                        class="-mb-px h-12 border-b-2 whitespace-nowrap {{ $tab === $key ? 'border-accent font-medium text-fg' : 'border-transparent text-muted hover:text-fg' }}">{{ $label }}</button>
            @endforeach
        </div>

        @if ($tab === 'subdomains')
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <button type="button" wire:click="openSubdomain" @disabled($subdomainRefusal) title="{{ $subdomainRefusal }}" class="{{ $primary }}"><x-icon name="plus" />{{ __('Add subdomain') }}</button>
                @if ($subdomainRefusal)
                    <span class="text-[13px] text-muted">{{ $subdomainRefusal }}</span>
                @endif
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full text-[13.5px] sm:min-w-[680px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Name') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium md:table-cell">{{ __('Document root') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Status') }}</th>
                            <th class="py-2.5 pr-5 pl-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($subdomains as $sub)
                            @php $s = $state($sub->name); @endphp
                            <tr wire:key="sub-{{ $sub->id }}" class="hover:bg-surface-2/60">
                                <td class="max-w-0 py-3 pr-3 pl-5 sm:w-[34%]">
                                    <a href="{{ $scheme }}://{{ $sub->name }}" target="_blank" rel="noopener" class="block font-mono break-all sm:truncate sm:break-normal text-[13px] hover:text-accent">{{ $sub->name }}</a>
                                    <span class="mt-0.5 block font-mono break-all sm:truncate sm:break-normal text-2xs text-muted md:hidden">{{ $sub->web_root }}</span>
                                    <span class="mt-1 block sm:hidden"><x-status-badge :status="$s['badge']" /></span>
                                </td>
                                <td class="hidden max-w-0 px-3 py-3 md:table-cell">
                                    <span class="block truncate font-mono text-[12.5px]" title="{{ $siteDir }}/{{ $sub->web_root }}">{{ $sub->web_root }}</span>
                                    <span class="text-2xs text-muted">{{ $sub->insideMainSite() ? __('Inside the main site') : __('Its own folder') }}</span>
                                </td>
                                <td class="hidden px-3 py-3 sm:table-cell" title="{{ $s['hint'] }}">
                                    <x-status-badge :status="$s['badge']" />
                                </td>
                                <td class="w-px py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                    <a href="{{ route('sites.files', ['site' => $site, 'path' => $sub->web_root]) }}" wire:navigate class="hidden text-[13px] text-accent hover:underline sm:inline">{{ __('Files') }}</a>
                                    <button type="button" wire:click="confirmRemove('subdomain', {{ $sub->id }})" class="text-[13px] sm:ml-3 text-crit hover:underline">{{ __('Remove') }}</button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-5 py-12 text-center">
                                    <p class="font-medium">{{ __('No subdomains yet') }}</p>
                                    <p class="mt-1 text-[13px] text-muted">{{ __('Serve a name like blog.:domain from its own folder or from a folder of the main site.', ['domain' => $site->domain]) }}</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="num border-t border-line px-5 py-3 text-2xs text-muted">
                {{ __(':text · Subdomains share the site\'s PHP version, user and logs.', ['text' => $subdomainUsage ? __(':text subdomains (plan)', ['text' => $subdomainUsage['text']]) : __(':count subdomain|:count subdomains', ['count' => $subdomains->count()])]) }}
            </p>
        @elseif ($tab === 'aliases')
            @php
                $aliases = $site->aliases ?? [];
                $pair = $site->wwwPair();
                $preferred = $site->preferredName();
                $other = $preferred === null ? null : ($preferred === $site->domain ? $pair : $site->domain);
                [$bareName, $wwwName] = str_starts_with($site->domain, 'www.') ? [$pair, $site->domain] : [$site->domain, $pair];
            @endphp
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <button type="button" wire:click="openAlias" @disabled($aliasRefusal) title="{{ $aliasRefusal }}" class="{{ $primary }}"><x-icon name="plus" />{{ __('Add domain alias') }}</button>
                @if ($aliasRefusal)
                    <span class="text-[13px] text-muted">{{ $aliasRefusal }}</span>
                @endif
            </div>
            <div class="flex flex-col gap-2 border-b border-line px-5 py-3 text-[13.5px] sm:flex-row sm:items-center sm:gap-4">
                <label for="preferred" class="shrink-0 sm:w-44">{{ __('Preferred address') }}</label>
                @if ($pair === null)
                    <p class="text-[13px] text-muted"><x-t text=":www is not on this site; add it to choose here which address visitors end up on."><x-slot:www><span class="font-mono">{{ str_starts_with($site->domain, 'www.') ? substr($site->domain, 4) : 'www.'.$site->domain }}</span></x-slot:www></x-t></p>
                @else
                    <select id="preferred" wire:change="setPreferred($event.target.value)" class="h-9 w-full rounded-md border border-line bg-surface px-2.5 font-mono text-[13px] sm:w-64">
                        <option value="bare" @selected($site->preferred_host === 'bare')>{{ $bareName }}</option>
                        <option value="www" @selected($site->preferred_host === 'www')>{{ $wwwName }}</option>
                        <option value="none" @selected($site->preferred_host === 'none')>{{ __('Both open the site (no redirect)') }}</option>
                    </select>
                    <p class="min-w-0 text-[13px] text-muted">
                        @if ($preferred === null)
                            {{ __('Both names open the site.') }}
                        @elseif ($site->redirectsToPreferred())
                            <x-t text=":from redirects permanently (301) to :to."><x-slot:from><span class="font-mono text-fg">{{ $other }}</span></x-slot:from><x-slot:to><span class="font-mono text-fg">{{ $preferred }}</span></x-slot:to></x-t>
                        @elseif ($site->isSuspended())
                            {{ __('No redirect while the site is suspended.') }}
                        @else
                            <x-t text="The redirect starts once :name is in the certificate; until then both names open the site."><x-slot:name><span class="font-mono text-fg">{{ $preferred }}</span></x-slot:name></x-t>
                        @endif
                    </p>
                @endif
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full text-[13.5px] sm:min-w-[680px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Name') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium md:table-cell">DNS</th>
                            <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Status') }}</th>
                            <th class="py-2.5 pr-5 pl-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($aliases as $alias)
                            @php $s = $state($alias); $zone = $zoneLink($alias); @endphp
                            <tr wire:key="alias-{{ $alias }}" class="hover:bg-surface-2/60">
                                <td class="max-w-0 py-3 pr-3 pl-5 sm:w-[34%]">
                                    <a href="{{ $scheme }}://{{ $alias }}" target="_blank" rel="noopener" class="block font-mono break-all sm:truncate sm:break-normal text-[13px] hover:text-accent">{{ $alias }}</a>
                                    @if ($alias === $pair && $alias === $other && $site->redirectsToPreferred())
                                        <span class="text-2xs text-muted">{{ __('Redirects to :name', ['name' => $preferred]) }}</span>
                                    @elseif ($alias === 'www.'.$site->domain)
                                        <span class="text-2xs text-muted">{{ __('Does not count toward the plan limit') }}</span>
                                    @endif
                                    <span class="mt-1 block sm:hidden"><x-status-badge :status="$s['badge']" /></span>
                                </td>
                                <td class="hidden px-3 py-3 md:table-cell">
                                    @if ($zone)
                                        <a href="{{ route('dns.show', $zone) }}" wire:navigate class="font-mono text-[12.5px] text-accent hover:underline">{{ $zone->name }}</a>
                                        <span class="block text-2xs text-muted">{{ __('On this server') }}</span>
                                    @else
                                        <span class="text-muted">{{ __('Elsewhere') }}</span>
                                    @endif
                                </td>
                                <td class="hidden px-3 py-3 sm:table-cell" title="{{ $s['hint'] }}">
                                    <x-status-badge :status="$s['badge']" />
                                </td>
                                <td class="w-px py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                    <button type="button" wire:click="confirmRemove('alias', @js($alias))" class="text-[13px] text-crit hover:underline">{{ __('Remove') }}</button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-5 py-12 text-center">
                                    <p class="font-medium">{{ __('No domain aliases') }}</p>
                                    <p class="mt-1 text-[13px] text-muted">{{ __('If you want another domain to open the same site, add it here.') }}</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="num border-t border-line px-5 py-3 text-2xs text-muted">
                {{ __(':text · Domain aliases use the site\'s files and settings as they are.', ['text' => $aliasUsage ? __(':text domain aliases and redirected domains (plan)', ['text' => $aliasUsage['text']]) : __(':aliases domain alias|:aliases domain aliases', ['aliases' => count($aliases)])]) }}
            </p>
        @else
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <button type="button" wire:click="openRedirect('domain')" @disabled($aliasRefusal) title="{{ $aliasRefusal }}" class="{{ $primary }}"><x-icon name="plus" />{{ __('Redirect a domain') }}</button>
                <button type="button" wire:click="openRedirect('path')" class="{{ $btn }}"><x-icon name="corner-up-right" />{{ __('Redirect a path') }}</button>
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full text-[13.5px] sm:min-w-[720px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Source') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Destination') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium md:table-cell">{{ __('Type') }}</th>
                            <th class="py-2.5 pr-5 pl-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($redirects as $redirect)
                            <tr wire:key="redirect-{{ $redirect->id }}" class="hover:bg-surface-2/60">
                                <td class="max-w-0 py-3 pr-3 pl-5 sm:w-[32%]">
                                    @if ($redirect->isDomain())
                                        @php $s = $state($redirect->source); @endphp
                                        <span class="block font-mono break-all sm:truncate sm:break-normal text-[13px]">{{ $redirect->source }}</span>
                                        <span class="text-2xs text-muted">{{ $redirect->with_www ? __('together with www · ') : '' }}</span><span class="text-2xs" title="{{ $s['hint'] }}"><x-status-badge :status="$s['badge']" /></span>
                                    @else
                                        <span class="block font-mono break-all sm:truncate sm:break-normal text-[13px]"><span class="text-muted">{{ $site->domain }}</span>{{ $redirect->source }}</span>
                                        <span class="text-2xs text-muted">{{ __('The path on the site and below it') }}</span>
                                    @endif
                                    <span class="mt-0.5 block font-mono break-all sm:truncate sm:break-normal text-2xs text-muted sm:hidden">→ {{ $redirect->target }}</span>
                                </td>
                                <td class="hidden max-w-0 px-3 py-3 sm:table-cell sm:w-[34%]">
                                    <span class="block truncate font-mono text-[12.5px]" title="{{ $redirect->target }}">{{ $redirect->target }}</span>
                                </td>
                                <td class="hidden px-3 py-3 whitespace-nowrap md:table-cell">
                                    {{ SiteRedirect::CODES[$redirect->code] ?? $redirect->code }}
                                    <span class="block text-2xs text-muted">{{ $redirect->keep_path ? __('Keeps the path') : __('Always to the same address') }}</span>
                                </td>
                                <td class="w-px py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                    <button type="button" wire:click="openEditRedirect({{ $redirect->id }})" class="text-[13px] text-accent hover:underline">{{ __('Edit') }}</button>
                                    <button type="button" wire:click="confirmRemove('redirect', {{ $redirect->id }})" class="ml-3 text-[13px] text-crit hover:underline">{{ __('Remove') }}</button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-5 py-12 text-center">
                                    <p class="font-medium">{{ __('No redirects') }}</p>
                                    <p class="mt-1 text-[13px] text-muted">{{ __('Send an old domain to this site, or a path on the site to another address.') }}</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('Browsers and search engines remember a Permanent (301) redirect; choose Temporary (302) while testing.') }}</p>
        @endif
    </section>

    @if ($certificateBehind)
        <div class="flex flex-wrap items-center gap-3 rounded-xl border border-line bg-surface px-5 py-3 text-[13px]">
            <x-icon name="shield-check" class="text-muted" />
            <span class="min-w-0 flex-1 basis-64 text-muted">{{ __('The site\'s certificate does not cover some names yet. Cpx retries every hour once their DNS points to this server.') }}</span>
            <button type="button" wire:click="updateCertificate" class="{{ $btn }}"><x-icon name="refresh-cw" class="size-3.5" />{{ __('Update the certificate now') }}</button>
        </div>
    @endif

    {{-- 添加子域名 --}}
    <x-modal :title="__('Add subdomain')" show="adding === 'subdomain'" close="$wire.adding = null">
        <form wire:submit="saveSubdomain">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Add subdomain') }}</h2>
            <div class="grid items-start gap-x-4 gap-y-1.5 p-5 text-[13.5px] sm:grid-cols-[7rem_minmax(0,1fr)]">
                <label for="sub-label" class="sm:pt-2">{{ __('Name') }}</label>
                <div>
                    <div class="flex items-center rounded-md border bg-surface focus-within:border-accent {{ $errors->has('label') ? 'border-crit' : 'border-line' }}">
                        <input id="sub-label" wire:model.live.debounce.300ms="label" required spellcheck="false" autocomplete="off" placeholder="{{ __('blog') }}" class="h-9 min-w-0 flex-1 bg-transparent px-3 font-mono text-[13px] outline-none">
                        <span class="truncate pr-3 font-mono text-[13px] text-muted">.{{ $site->domain }}</span>
                    </div>
                    @error('label') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>

                <span class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Document root') }}</span>
                <div class="space-y-2" role="radiogroup">
                    @foreach (['own' => [__('Its own folder'), __('Files separate from the main site')], 'inside' => [__('Inside the main site'), __('Serves a folder of the main site')], 'custom' => [__('Another folder'), __('Write a path in the site folder')]] as $mode => [$name, $hint])
                        <label class="flex cursor-pointer items-start gap-2.5 rounded-md border px-3 py-2 {{ $rootMode === $mode ? 'border-accent bg-accent-soft/40' : 'border-line hover:bg-surface-2' }}">
                            <input type="radio" wire:model.live="rootMode" value="{{ $mode }}" class="mt-0.5 size-4 accent-accent">
                            <span><span class="font-medium">{{ $name }}</span><span class="block text-2xs text-muted">{{ $hint }}</span></span>
                        </label>
                    @endforeach
                    @if ($rootMode === 'custom')
                        <input wire:model.live.debounce.300ms="customRoot" aria-label="{{ __('Folder') }}" spellcheck="false" autocomplete="off" placeholder="public_html/shop" class="{{ $field }} font-mono {{ $errors->has('customRoot') ? 'border-crit' : 'border-line' }}">
                    @endif
                    @error('customRoot')
                        <p class="text-[13px] text-crit">{{ $message }}</p>
                    @else
                        <p class="font-mono text-2xs break-all text-muted">{{ $siteDir }}/{{ $previewRoot }}</p>
                    @enderror
                </div>
            </div>
            <p class="px-5 pb-1 text-2xs text-muted">{{ __('If the folder does not exist, it is created with a welcome page in it. The subdomain runs with the site\'s PHP version and user.') }}</p>
            <div class="mt-3 flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="closeForm" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="{{ $primary }}">{{ __('Add') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 添加域名别名 --}}
    <x-modal :title="__('Add domain alias')" show="adding === 'alias'" close="$wire.adding = null">
        <form wire:submit="saveAlias">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Add domain alias') }}</h2>
            <div class="grid items-start gap-x-4 gap-y-1.5 p-5 text-[13.5px] sm:grid-cols-[7rem_minmax(0,1fr)]">
                <label for="alias-name" class="sm:pt-2">{{ __('Domain') }}</label>
                <div>
                    <input id="alias-name" wire:model.live.debounce.400ms="aliasName" required spellcheck="false" autocomplete="off" placeholder="{{ __('example.com') }}" class="{{ $field }} font-mono {{ $errors->has('aliasName') ? 'border-crit' : 'border-line' }}">
                    @error('aliasName')
                        <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                    @else
                        <p class="mt-1.5 text-2xs text-muted"><x-t text="This name opens the same files as :domain."><x-slot:domain><span class="font-mono">{{ $site->domain }}</span></x-slot:domain></x-t></p>
                    @enderror
                </div>

                <span class="mt-2.5 sm:mt-0 sm:pt-2">DNS</span>
                <div class="text-[13px] sm:pt-2">
                    @if ($aliasZone)
                        <p><x-t text="The address records are written to the :name zone."><x-slot:name><span class="font-mono">{{ $aliasZone->name }}</span></x-slot:name></x-t></p>
                    @elseif ($canDns)
                        <label class="flex items-start gap-2">
                            <input type="checkbox" wire:model="createZone" class="mt-0.5 size-4 accent-accent">
                            <span>{{ __('Create a DNS zone for this domain') }}<span class="block text-2xs text-muted">{{ __('Works once you point the domain\'s name servers to this server.') }}</span></span>
                        </label>
                    @else
                        <p class="text-muted">{{ __('Point the domain\'s A record to this server\'s address.') }}</p>
                    @endif
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="closeForm" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="{{ $primary }}">{{ __('Add') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 添加转发 / 编辑 --}}
    <x-modal :title="__('Forwarding')" show="adding === 'redirect'" close="$wire.adding = null">
        <form wire:submit="saveRedirect">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $editRedirectId ? __('Edit redirect') : ($redirectKind === 'domain' ? __('Redirect a domain') : __('Redirect a path')) }}</h2>
            <div class="grid items-start gap-x-4 gap-y-1.5 p-5 text-[13.5px] sm:grid-cols-[7rem_minmax(0,1fr)]">
                <label for="redirect-source" class="sm:pt-2">{{ $redirectKind === 'domain' ? __('Domain') : __('Path') }}</label>
                <div>
                    @if ($redirectKind === 'domain')
                        <input id="redirect-source" wire:model.live.debounce.400ms="source" @disabled($editRedirectId) required spellcheck="false" autocomplete="off" placeholder="{{ __('old-domain.com') }}" class="{{ $field }} font-mono disabled:bg-surface-2 {{ $errors->has('source') ? 'border-crit' : 'border-line' }}">
                        @unless ($editRedirectId)
                            <label class="mt-2 flex items-center gap-2 text-[13px]">
                                <input type="checkbox" wire:model="withWww" class="size-4 accent-accent">
                                <span>{{ __('Also redirect the name starting with www') }}</span>
                            </label>
                        @endunless
                    @else
                        <div class="flex items-center rounded-md border bg-surface focus-within:border-accent {{ $errors->has('source') ? 'border-crit' : 'border-line' }} {{ $editRedirectId ? 'bg-surface-2' : '' }}">
                            <span class="truncate pl-3 font-mono text-[13px] text-muted">{{ $site->domain }}</span>
                            <input id="redirect-source" wire:model="source" @disabled($editRedirectId) required spellcheck="false" autocomplete="off" placeholder="{{ __('/old-page') }}" class="h-9 min-w-0 flex-1 bg-transparent pr-3 font-mono text-[13px] outline-none">
                        </div>
                    @endif
                    @error('source')
                        <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                    @else
                        @if ($redirectKind === 'path')
                            <p class="mt-1.5 text-2xs text-muted">{{ __('Addresses below it are redirected too (like /old-page/sub). It applies to all of the site\'s names.') }}</p>
                        @elseif (! $editRedirectId && $redirectZone)
                            <p class="mt-1.5 text-2xs text-muted"><x-t text="The address records are written to the :name zone."><x-slot:name><span class="font-mono">{{ $redirectZone->name }}</span></x-slot:name></x-t></p>
                        @elseif (! $editRedirectId && $canDns)
                            <label class="mt-2 flex items-start gap-2 text-[13px]">
                                <input type="checkbox" wire:model="createZone" class="mt-0.5 size-4 accent-accent">
                                <span>{{ __('Create a DNS zone for this domain') }}</span>
                            </label>
                        @endif
                    @enderror
                </div>

                <label for="redirect-target" class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Destination') }}</label>
                <div>
                    <input id="redirect-target" wire:model="target" required spellcheck="false" autocomplete="off" placeholder="{{ $redirectKind === 'domain' ? 'https://'.$site->domain : __('/new-page or https://…') }}" class="{{ $field }} font-mono {{ $errors->has('target') ? 'border-crit' : 'border-line' }}">
                    @error('target') <p class="mt-1.5 text-[13px] break-words text-crit">{{ $message }}</p> @enderror
                </div>

                <label for="redirect-code" class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Type') }}</label>
                <div>
                    <select id="redirect-code" wire:model="code" class="{{ $field }} border-line sm:w-48">
                        @foreach (SiteRedirect::CODES as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>

                <span class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Rest of the address') }}</span>
                <label class="flex items-start gap-2 text-[13px] sm:pt-2">
                    <input type="checkbox" wire:model="keepPath" class="mt-0.5 size-4 accent-accent">
                    <span>{{ __('Add the requested path to the end of the target') }}
                        <span class="block text-2xs text-muted">{{ $redirectKind === 'domain' ? __('old-domain.com/product/5 → target/product/5') : __('/old-page/sub → target/sub') }}</span>
                    </span>
                </label>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="closeForm" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="{{ $primary }}">{{ $editRedirectId ? __('Save') : __('Add') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 移除确认 --}}
    <x-modal :title="__('Remove')" show="removing" close="$wire.removing = null" size="max-w-md">
        @if ($removing)
            @php
                [$rk, $rkey] = $removing;
                $rname = match ($rk) {
                    'subdomain' => $subdomains->find($rkey)?->name,
                    'alias' => $rkey,
                    default => $redirects->find($rkey)?->source,
                };
            @endphp
            <div class="p-5 text-[13.5px]">
                <p class="font-semibold"><x-t text="Remove :rname?"><x-slot:rname><span class="font-mono">{{ $rname }}</span></x-slot:rname></x-t></p>
                <p class="mt-1 text-[13px] text-muted">
                    @if ($rk === 'subdomain')
                        {{ __('The name no longer answers. Its folder and files are not deleted.') }}
                    @elseif ($rk === 'alias')
                        {{ __('This name no longer opens the site. The address records written on this server are removed too; the domain\'s own DNS zone stays.') }}
                    @else
                        {{ __('The redirect stops.') }}
                    @endif
                    {{ __('You can undo it within 10 minutes.') }}
                </p>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" wire:click="$set('removing', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="button" wire:click="remove" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Remove') }}</button>
                </div>
            </div>
        @endif
    </x-modal>
</div>
