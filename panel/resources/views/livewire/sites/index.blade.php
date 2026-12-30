@php $admin = auth()->user()->is_admin; @endphp
<div class="space-y-6">
    {{-- 代理处理站点期间持续刷新。 --}}
    @if ($busy)
        <div wire:poll.2s hidden></div>
    @endif

    <div>
        <h1 class="text-[22px] font-semibold tracking-tight">{{ __('Sites') }}</h1>
        <p class="mt-1 text-[13px] text-muted">{{ $admin ? __('Manage the websites and domains on the server.') : __('Manage your websites and domains.') }}</p>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            <button type="button" wire:click="openCreate" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">
                <x-icon name="plus" />{{ __('Add site') }}
            </button>
            @if ($admin)
                <a href="{{ route('sites.migrate') }}" wire:navigate class="flex h-9 items-center gap-2 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">
                    <x-icon name="download" />{{ __('Move from another server') }}
                </a>
            @endif
            <label class="relative ml-auto w-full sm:w-64">
                <span class="sr-only">{{ __('Search sites') }}</span>
                <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
                <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search') }}"
                       class="h-9 w-full rounded-md border border-transparent bg-surface-2 pr-3 pl-9 text-[13.5px] outline-none focus:border-accent focus:bg-surface">
            </label>
        </div>

        <div class="relative overflow-x-auto">
            <table class="w-full min-w-[680px] text-[13.5px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Domain') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('System user') }}</th>
                        @if ($admin)<th class="px-3 py-2.5 font-medium">{{ __('Customer') }}</th>@endif
                        <th class="px-3 py-2.5 font-medium">PHP</th>
                        <th class="px-3 py-2.5 text-right font-medium">
                            <button type="button" wire:click="$set('sort', '{{ $sort === 'traffic' ? '' : 'traffic' }}')" class="inline-flex items-center gap-1 uppercase hover:text-fg" title="{{ __('Sort by this month\'s traffic') }}">
                                {{ __('Traffic (this month)') }}@if ($sort === 'traffic')<x-icon name="arrow-down" class="size-3" />@endif
                            </button>
                        </th>
                        <th class="py-2.5 pr-5 pl-3 font-medium">{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @forelse ($sites as $site)
                        <tr wire:key="site-{{ $site->id }}" class="hover:bg-surface-2/60">
                            <td class="py-3 pr-3 pl-5 font-mono text-[13px]">
                                <a href="{{ route('sites.show', $site) }}" wire:navigate class="hover:text-accent">{{ $site->domain }}</a>
                                @if ($site->preview)<span class="ml-1.5 rounded-full bg-surface-2 px-1.5 py-0.5 font-sans text-2xs text-muted" title="{{ __('Laravel preview environment') }}">{{ __('Preview') }}</span>@endif
                            </td>
                            <td class="px-3 py-3 font-mono text-[13px] text-muted">{{ $site->systemUser->name }}</td>
                            @if ($admin)
                                <td class="px-3 py-3">
                                    @if ($owner = $site->systemUser->customer)
                                        <a href="{{ route('customers.show', $owner) }}" wire:navigate class="hover:text-accent">{{ $owner->displayName() }}</a>
                                        @if ($owner->isSuspended())<span class="ml-1.5 rounded-full bg-warn-soft px-1.5 py-0.5 text-2xs font-medium text-warn">{{ __('Suspended') }}</span>@endif
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                            @endif
                            <td class="px-3 py-3 font-mono text-[13px]">{{ $site->php_version }}</td>
                            <td class="px-3 py-3 text-right whitespace-nowrap num">
                                @if ($site->status === \App\Enums\SiteStatus::Active)
                                    <a href="{{ route('sites.stats', $site) }}" wire:navigate @class(['hover:text-accent', 'text-muted' => ! ($traffic[$site->id] ?? 0)])>{{ \App\Support\Bytes::format((int) ($traffic[$site->id] ?? 0)) }}</a>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="py-3 pr-5 pl-3">
                                <div class="flex items-center justify-end gap-2">
                                    @if ($site->suspendedBySite())
                                        <span class="rounded-full bg-warn-soft px-2 py-0.5 text-2xs font-medium whitespace-nowrap text-warn">{{ __('Suspended') }}</span>
                                    @endif
                                    @if ($site->status === \App\Enums\SiteStatus::Active && $site->isDown())
                                        <a href="{{ route('sites.show', $site) }}" wire:navigate title="{{ $site->uptime_error }}" class="inline-flex items-center gap-1.5 rounded-full bg-crit-soft px-2 py-0.5 text-2xs font-medium whitespace-nowrap text-crit"><i class="size-1.5 rounded-full bg-crit"></i>{{ __('Not responding') }}</a>
                                    @else
                                        <x-status-badge :status="$site->status" />
                                    @endif
                                    @if ($site->status === \App\Enums\SiteStatus::Active)
                                        @if ($site->suspendedBySite())
                                            @if ($admin || $site->suspended_by === auth()->id())
                                                <button type="button" wire:click="resume({{ $site->id }})" wire:confirm="{{ __('Serve :domain again? Visitors see the site instead of the suspension page.', ['domain' => $site->domain]) }}" class="h-7 rounded-md border border-line px-2.5 text-[12.5px] whitespace-nowrap hover:bg-surface-2">{{ __('Resume') }}</button>
                                            @endif
                                        @elseif (! $site->customerSuspended())
                                            <button type="button" wire:click="openSuspend({{ $site->id }})" class="h-7 rounded-md border border-line px-2.5 text-[12.5px] whitespace-nowrap text-muted hover:bg-surface-2 hover:text-fg">{{ __('Suspend') }}</button>
                                        @endif
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $admin ? 6 : 5 }}" class="px-5 py-12 text-center">
                                @if ($search !== '')
                                    <p class="text-muted">{{ __('No sites match your search.') }}</p>
                                @else
                                    <p class="font-medium">{{ __('No sites yet') }}</p>
                                    <p class="mt-1 text-[13px] text-muted">{{ __('Add your first site; Cpx prepares the system user and the Nginx and PHP-FPM settings.') }}</p>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($sites->total() > 0)
            <div class="flex items-center gap-3 border-t border-line px-5 py-3 text-2xs text-muted num">
                <span>{{ __(':sites–:sites2 of :sites3 sites', ['sites' => $sites->firstItem(), 'sites2' => $sites->lastItem(), 'sites3' => $sites->total()]) }}</span>
                @if ($sites->hasPages())
                    <span class="ml-auto flex items-center gap-1">
                        <button type="button" wire:click="previousPage" @disabled($sites->onFirstPage()) class="h-7 rounded-md border border-line px-2.5 text-[12.5px] text-fg hover:bg-surface-2 disabled:opacity-40">{{ __('Previous') }}</button>
                        <span class="px-2">{{ __('Page :sites of :sites2', ['sites' => $sites->currentPage(), 'sites2' => $sites->lastPage()]) }}</span>
                        <button type="button" wire:click="nextPage" @disabled(! $sites->hasMorePages()) class="h-7 rounded-md border border-line px-2.5 text-[12.5px] text-fg hover:bg-surface-2 disabled:opacity-40">{{ __('Next') }}</button>
                    </span>
                @endif
            </div>
        @endif
    </section>

    {{-- 添加站点 --}}
    <x-modal :title="__('Add site')" show="creating">
        <form wire:submit="create" class="flex max-h-[calc(100vh-2rem)] flex-col">
            <h2 class="flex h-12 shrink-0 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Add site') }}</h2>
            <div class="space-y-4 overflow-y-auto p-5 text-[13.5px]">
                @if ($agentError)
                    <p class="relative overflow-hidden rounded-md bg-crit-soft py-2.5 pr-3 pl-4 text-[13px] text-crit">
                        <span class="absolute inset-y-0 left-0 w-1 bg-crit"></span>{{ $agentError }}
                    </p>
                @endif
                <div>
                    <label for="domain" class="mb-1.5 block">{{ __('Domain') }}</label>
                    <input id="domain" wire:model.live.debounce.400ms="domain" required placeholder="{{ __('example.com') }}" autocomplete="off" spellcheck="false"
                           class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('domain') ? 'border-crit' : 'border-line' }}">
                    @error('domain') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>
                @php
                    $typed = \App\Support\Hostnames::normalize($domain);
                    $bare = \App\Support\Hostnames::isValidDomain($typed) ? preg_replace('/^www\./', '', $typed) : __('example.com');
                @endphp
                <div>
                    <label for="address" class="mb-1.5 block">{{ __('Preferred address') }}</label>
                    <select id="address" wire:model.live="address" class="h-9 w-full rounded-md border border-line bg-surface px-2.5 font-mono text-[13px]">
                        <option value="bare">{{ $bare }}</option>
                        <option value="www">www.{{ $bare }}</option>
                        <option value="none">{{ __('Both open the site (no redirect)') }}</option>
                        <option value="only">{{ __('Only :domain (without www.)', ['domain' => $bare]) }}</option>
                    </select>
                    <p class="mt-1.5 text-[12.5px] text-muted">
                        @switch($address)
                            @case('www')
                                <x-t text=":from redirects permanently (301) to :to, so search engines see one address."><x-slot:from><span class="font-mono">{{ $bare }}</span></x-slot:from><x-slot:to><span class="font-mono">www.{{ $bare }}</span></x-slot:to></x-t>
                                @break
                            @case('none')
                                <x-t text=":domain and :www both open the site."><x-slot:domain><span class="font-mono">{{ $bare }}</span></x-slot:domain><x-slot:www><span class="font-mono">www.{{ $bare }}</span></x-slot:www></x-t>
                                @break
                            @case('only')
                                <x-t text=":www is not added, and no DNS record is written for it."><x-slot:www><span class="font-mono">www.{{ $bare }}</span></x-slot:www></x-t>
                                @break
                            @default
                                <x-t text=":from redirects permanently (301) to :to, so search engines see one address."><x-slot:from><span class="font-mono">www.{{ $bare }}</span></x-slot:from><x-slot:to><span class="font-mono">{{ $bare }}</span></x-slot:to></x-t>
                        @endswitch
                    </p>
                </div>
                @if ($admin && $customers->isNotEmpty())
                    <div>
                        <label for="customerId" class="mb-1.5 block">{{ __('Customer') }}</label>
                        <select id="customerId" wire:model.live="customerId" class="h-9 w-full rounded-md border border-line bg-surface px-2.5 text-[13.5px]">
                            <option value="">{{ __('No customer (administrator)') }}</option>
                            @foreach ($customers as $c)
                                <option value="{{ $c->id }}">{{ $c->displayName() }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1.5 text-2xs text-muted">{{ __('A customer\'s site counts toward their plan limits and appears in the customer panel.') }}</p>
                    </div>
                @endif
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label for="systemUser" class="mb-1.5 block">{{ __('System user') }}</label>
                        <input id="systemUser" wire:model.live.debounce.400ms="systemUser" required autocomplete="off" spellcheck="false" @readonly(! $admin || $customerId !== '')
                               class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none read-only:bg-surface-2 read-only:text-muted focus:border-accent {{ $errors->has('systemUser') ? 'border-crit' : 'border-line' }}">
                        @error('systemUser')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ ! $admin ? __('Your account\'s system user; the files belong to it.') : ($customerId !== '' ? __('The customer\'s system user; the files belong to it.') : __('The files belong to this user. If it exists, the existing user is used.')) }}</p>
                        @enderror
                    </div>
                    <div>
                        <label for="phpVersion" class="mb-1.5 block">{{ __('PHP version') }}</label>
                        <select id="phpVersion" wire:model="phpVersion" @disabled($phpVersions === []) class="h-9 w-full rounded-md border border-line bg-surface px-2.5 font-mono text-[13px]">
                            @foreach ($phpVersions as $v)
                                <option value="{{ $v }}">{{ $v }}</option>
                            @endforeach
                        </select>
                        @error('phpVersion') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                </div>
                @if ($admin && $heldBy === null && ($cloudflare !== null || $cloudflareAccounts->isNotEmpty()))
                    @php $ns = implode(', ', array_map(fn ($n) => rtrim($n, '.'), app(\App\Services\Dns\DnsSettings::class)->nameservers())); @endphp
                    <fieldset>
                        <legend class="mb-1.5">{{ __('DNS') }}</legend>
                        <div class="space-y-2.5">
                            @if ($cloudflare !== null)
                                <label class="flex items-start gap-2.5">
                                    <input type="radio" wire:model.live="dns" value="cloudflare" class="mt-0.5 size-4 accent-accent">
                                    <span>
                                        <span class="block">{{ __('Cloudflare') }} <span class="text-muted">· {{ __('found in the :account account', ['account' => $cloudflare['account']]) }}</span></span>
                                        <span class="block text-2xs text-muted">{{ __('Records are written to Cloudflare; existing records are kept.') }} {{ ($cloudflare['zone']['status'] ?? '') === 'active' ? __('The domain is active at Cloudflare.') : __('Cloudflare is waiting for the domain\'s name servers to change.') }}</span>
                                    </span>
                                </label>
                            @elseif ($cloudflareAccounts->contains(fn ($a) => $a->account_id !== null))
                                <label class="flex items-start gap-2.5">
                                    <input type="radio" wire:model.live="dns" value="cloudflare-new" class="mt-0.5 size-4 accent-accent">
                                    <span>
                                        <span class="block">{{ __('Add to Cloudflare') }}</span>
                                        <span class="block text-2xs text-muted">{{ __('The domain is not in the connected accounts; it is added to the account you choose. Then set its name servers at the registrar to Cloudflare\'s.') }}</span>
                                    </span>
                                </label>
                                @if ($dns === 'cloudflare-new')
                                    <div class="pl-6">
                                        <select wire:model="cloudflareAccountId" aria-label="{{ __('Cloudflare account') }}" class="h-9 w-full rounded-md border border-line bg-surface px-2.5 text-[13.5px]">
                                            <option value="">{{ __('Choose an account') }}</option>
                                            @foreach ($cloudflareAccounts->filter(fn ($a) => $a->account_id !== null) as $a)
                                                <option value="{{ $a->id }}">{{ $a->label() }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endif
                            @endif
                            @if ($dns !== 'local')
                                <label class="ml-6 flex items-start gap-2.5">
                                    <input type="checkbox" wire:model="proxied" class="mt-0.5 size-4 accent-accent">
                                    <span>
                                        <span class="block">{{ __('Visitors come through Cloudflare (proxy)') }}</span>
                                        <span class="block text-2xs text-muted">{{ $address === 'only' ? __(':domain opens with the orange cloud. Mail records are always DNS only.', ['domain' => $bare]) : __(':domain and www open with the orange cloud. Mail records are always DNS only.', ['domain' => $bare]) }}</span>
                                    </span>
                                </label>
                            @endif
                            <label class="flex items-start gap-2.5">
                                <input type="radio" wire:model.live="dns" value="local" class="mt-0.5 size-4 accent-accent">
                                <span>
                                    <span class="block">{{ __('This server\'s DNS') }}</span>
                                    @if ($ns !== '')<span class="block text-2xs text-muted">{{ __('The domain\'s name servers must be :ns.', ['ns' => $ns]) }}</span>@endif
                                </span>
                            </label>
                        </div>
                        @error('dns') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </fieldset>
                    @if ($dns === 'cloudflare' && $cloudflare !== null)
                        <div class="rounded-md bg-surface-2 p-3.5">
                            <p class="mb-2 font-medium">{{ __('Records that change at Cloudflare') }}</p>
                            @if ($cloudflare['error'])
                                <p class="text-[13px] text-crit">{{ $cloudflare['error'] }}</p>
                            @elseif ($cloudflare['preview']['changes'] === [])
                                <p class="text-[13px] text-muted">{{ __('None: the records at Cloudflare already point at this server.') }}</p>
                            @else
                                <ul class="divide-y divide-line">
                                    @foreach ($cloudflare['preview']['changes'] as $c)
                                        <li class="py-2 font-mono text-[12.5px]">
                                            <span class="flex flex-wrap items-baseline gap-x-2"><span class="break-all">{{ $c['name'] }}</span><span class="text-2xs text-muted">{{ str_replace('/', ' → ', $c['type']) === $c['type'] ? $c['type'] : '' }}</span></span>
                                            <span class="mt-0.5 block break-all">
                                                @if ($c['from'] !== [])<span class="text-muted line-through">{{ implode(', ', $c['from']) }}</span>@else<span class="text-muted">{{ __('new') }}</span>@endif → {{ implode(', ', $c['to']) }}
                                            </span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            @if (! $cloudflare['error'])
                                <p class="mt-2 text-2xs text-muted">{{ $cloudflare['preview']['kept'] === 0 ? __('There are no other records at Cloudflare.') : trans_choice('{1} The other record stays as it is and is taken into Cpx. If mail is set up on this server, missing mail records are added; existing ones are not changed.|[2,*] The other :count records stay as they are and are taken into Cpx. If mail is set up on this server, missing mail records are added; existing ones are not changed.', $cloudflare['preview']['kept'], ['count' => $cloudflare['preview']['kept']]) }}</p>
                            @endif
                        </div>
                    @endif
                @elseif ($admin && $heldBy !== null && $heldBy->atCloudflare())
                    <p class="text-2xs text-muted">{{ __('DNS: records go to the :zone zone, which is at Cloudflare.', ['zone' => $heldBy->name]) }}</p>
                @endif
                @if ($templates->isNotEmpty())
                    <div>
                        <label for="templateId" class="mb-1.5 block">{{ __('Application') }}</label>
                        <select id="templateId" wire:model.live="templateId" class="h-9 w-full rounded-md border border-line bg-surface px-2.5 text-[13.5px]">
                            <option value="">{{ __('None (empty site)') }}</option>
                            @foreach ($templates as $t)
                                <option value="{{ $t->id }}">{{ $t->name }}@if ($t->versionLabel()) · {{ $t->versionLabel() }}@endif</option>
                            @endforeach
                        </select>
                        @if (! $picked)<p class="mt-1.5 text-2xs text-muted">{{ __('If you pick an application template, it is installed once the site is created.') }}</p>@endif
                    </div>
                    @if ($picked)
                        @include('livewire.partials.template-form', ['template' => $picked, 'summary' => $summary])
                        <p class="text-2xs text-muted">{{ __('The site is created, a certificate is issued, then the application is installed. You can follow the install live on the Laravel page.') }}</p>
                    @endif
                @endif
            </div>
            <div class="flex shrink-0 justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('creating', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" @disabled($phpVersions === []) wire:loading.attr="disabled" wire:target="create"
                        class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ $picked ? __('Create site and install') : __('Create the site') }}</button>
            </div>
        </form>
    </x-modal>

    <x-modal :title="__('Suspend site')" show="suspending" size="max-w-md">
        <form wire:submit="suspend" class="space-y-4 p-5">
            <p class="text-[13.5px] text-muted">{{ __('Visitors see a suspension page; PHP, the application and the site\'s cron jobs stop until you resume it. The files and the database stay where they are.') }}</p>
            @if ($admin)
                <div>
                    <label for="suspend-reason" class="mb-1.5 block text-[13px]">{{ __('Reason (shown on the page)') }}</label>
                    <input id="suspend-reason" wire:model="suspendReason" maxlength="120" autocomplete="off"
                           class="h-9 w-full rounded-md border border-line bg-surface px-2.5 text-[13.5px]" placeholder="{{ __('Optional, for example: unpaid invoice') }}">
                    @error('suspendReason')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@enderror
                </div>
            @endif
            <div class="flex justify-end gap-2 border-t border-line pt-4">
                <button type="button" wire:click="$set('suspending', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="suspend"
                        class="h-9 rounded-md bg-warn px-3.5 text-[13.5px] font-medium text-on-warn hover:brightness-110 disabled:opacity-40">{{ __('Suspend site') }}</button>
            </div>
        </form>
    </x-modal>
</div>
