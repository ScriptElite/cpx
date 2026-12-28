@php
    use App\Services\Customers\Quotas;
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13.5px] outline-none focus:border-accent';
    $worst = Quotas::worst($report);
    $siteCount = $accounts->sum(fn ($a) => $a->sites->count());
@endphp
<div class="space-y-6">
    {{-- 标题 --}}
    <div>
        <nav class="flex items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
            <a href="{{ route('customers.index') }}" wire:navigate class="flex items-center gap-1 hover:text-accent"><x-icon name="arrow-left" class="size-3.5" />{{ __('Customers & Plans') }}</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <span class="truncate text-fg">{{ $customer->displayName() }}</span>
        </nav>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
            <div class="flex min-w-0 items-center gap-3">
                <h1 class="truncate text-[22px] font-semibold tracking-tight">{{ $customer->displayName() }}</h1>
                <x-customer-status :customer="$customer" />
                <div class="relative" x-data="{ open: false }">
                    <button type="button" @click="open = !open" class="grid size-8 place-items-center rounded-md text-muted hover:bg-surface-2 hover:text-fg" aria-label="{{ __('More actions') }}"><x-icon name="ellipsis-vertical" /></button>
                    <div x-show="open" x-cloak @click.outside="open = false" class="absolute top-full left-0 z-20 mt-1 w-52 rounded-lg border border-line bg-surface py-1 text-[13.5px] shadow-lg">
                        @if ($customer->suspended_at)
                            <button type="button" wire:click="unsuspend" @click="open = false" class="w-full px-3 py-2 text-left hover:bg-surface-2">{{ __('Activate') }}</button>
                        @else
                            <button type="button" wire:click="openSuspend" @click="open = false" class="w-full px-3 py-2 text-left hover:bg-surface-2">{{ __('Suspend') }}</button>
                        @endif
                        <button type="button" wire:click="openDelete" @click="open = false" class="w-full px-3 py-2 text-left text-crit hover:bg-surface-2">{{ __('Delete customer') }}</button>
                    </div>
                </div>
            </div>
            @if ($customer->user)
                <form method="POST" action="{{ route('customers.impersonate', $customer) }}">
                    @csrf
                    <button type="submit" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2">
                        <x-icon name="log-in" />{{ __('Sign in as customer') }}
                    </button>
                </form>
            @endif
        </div>
        <p class="mt-1 text-[13px] text-muted">
            <x-t text=":name:email · :username · :name2 plan" :with="['name' => $customer->company ? $customer->name.' · ' : '', 'email' => $customer->email, 'name2' => $customer->package->name]"><x-slot:username><span class="font-mono">{{ $customer->username }}</span></x-slot:username></x-t>
        </p>
    </div>

    @if ($customer->suspended_at)
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-warn"></span>
            <x-icon name="circle-pause" class="text-warn" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('This customer was suspended on :suspended_at', ['suspended_at' => \App\Support\When::dateTime($customer->suspended_at)]) }}</p>
                <p class="mt-0.5 text-[13px] text-muted">
                    @if ($customer->suspend_reason){{ __('Reason: :reason.', ['reason' => $customer->suspend_reason]) }} @endif{{ __('Their sites show the suspension page, their mail is held and they cannot enter the panel. Their data was not deleted.') }}
                </p>
            </div>
            <button type="button" wire:click="unsuspend" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">
                <x-icon name="circle-play" class="size-3.5" />{{ __('Activate') }}
            </button>
        </div>
    @endif

    @if ($customer->user?->isInvited())
        <div class="flex flex-wrap items-center gap-3 rounded-xl border border-info/30 bg-info-soft px-5 py-3 text-[13.5px]">
            <x-icon name="key-round" class="shrink-0 text-info" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('Invitation pending') }}</p>
                <p class="mt-0.5 text-[13px] text-muted">{{ __('If the activation link was not copied, generate a new one and copy it here. Generating a new link invalidates the previous link immediately.') }}</p>
            </div>
            <button type="button" wire:click="newInvite" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] font-medium hover:bg-surface-2">
                <x-icon name="refresh-cw" class="size-3.5" />{{ __('Regenerate activation link') }}
            </button>
        </div>
    @endif

    @if ($enforcing)
        <x-disk-full-notice :customer="$customer">
            <button type="button" wire:click="$set('tab', 'details')" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">
                <x-icon name="hard-drive" class="size-3.5" />{{ __('Change disk limit') }}
            </button>
        </x-disk-full-notice>
    @endif

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
            @foreach (['usage' => __('Usage'), 'sites' => __('Sites (:site_count)', ['site_count' => $siteCount]), 'details' => __('Details and plan')] as $key => $label)
                <button type="button" role="tab" wire:click="$set('tab', @js($key))" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                        class="-mb-px flex h-12 items-center gap-1.5 border-b-2 whitespace-nowrap {{ $tab === $key ? 'border-accent font-medium text-fg' : 'border-transparent text-muted hover:text-fg' }}">
                    {{ $label }}
                    @if ($key === 'usage' && $worst !== 'ok')<i @class(['size-1.5 rounded-full', 'bg-warn' => $worst === 'warn', 'bg-crit' => $worst === 'crit'])></i>@endif
                </button>
            @endforeach
        </div>

        @if ($tab === 'usage')
            @if ($agentError)
                <p class="border-b border-line px-5 py-3 text-[13px] text-crit">{{ $agentError }}</p>
            @endif
            @include('livewire.customers.usage', ['report' => $report])
            <div class="flex flex-wrap items-center gap-3 border-t border-line px-5 py-3 text-[13px] text-muted">
                <span>
                    {{ __('Disk is the total of site files, mail, databases and Laravel backups. :measured_at', ['measured_at' => $measuredAt ? __('Last measured :format.', ['format' => \App\Support\When::dateTime(\Illuminate\Support\Carbon::parse($measuredAt))]) : __('Not measured yet.')]) }}
                </span>
                <span class="basis-full sm:basis-auto">
                    @if ($enforcing)
                        {{ __('The disk limit is enforced by the file system: once it is full, files cannot be written and incoming mail is held back.') }}
                    @else
                        <x-t text="On this server the disk limit is only a warning (:link)."><x-slot:link><a href="{{ route('settings.server') }}" wire:navigate class="text-accent hover:underline">{{ __('Server settings') }}</a></x-slot:link></x-t>
                    @endif
                </span>
                <a href="{{ route('customers.usage', $customer) }}" wire:navigate class="ml-auto text-[13px] text-accent hover:underline">{{ __('Disk and traffic details') }}</a>
                <button type="button" wire:click="measure" wire:loading.attr="disabled" wire:target="measure" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] text-fg hover:bg-surface-2 disabled:opacity-60">
                    <x-icon name="refresh-cw" class="size-3.5" wire:loading.class="animate-spin" wire:target="measure" />{{ __('Measure now') }}
                </button>
            </div>
        @elseif ($tab === 'sites')
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <a href="{{ route('sites.index', ['customer' => $customer->id]) }}" wire:navigate class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">
                    <x-icon name="plus" />{{ __('Add site') }}
                </a>
                <button type="button" wire:click="openAttach" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2">
                    <x-icon name="link" />{{ __('Link an existing site') }}
                </button>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[640px] text-[13.5px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Domain') }}</th>
                            <th class="px-3 py-2.5 font-medium">PHP</th>
                            <th class="px-3 py-2.5 font-medium">SSL</th>
                            <th class="py-2.5 pr-5 pl-3 font-medium">{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    @forelse ($accounts as $account)
                        <tbody wire:key="account-{{ $account->id }}" class="divide-y divide-line border-b border-line">
                            <tr class="bg-surface-2/50">
                                <td colspan="4" class="py-2 pr-5 pl-5">
                                    <div class="flex items-center gap-2 text-[13px]">
                                        <x-icon name="user-round" class="size-3.5 text-muted" />
                                        <span class="font-mono">{!! e($account->name) !!}</span>
                                        <span class="text-muted">{{ __('· :sites site:disk_bytes|· :sites sites:disk_bytes', ['sites' => $account->sites->count(), 'disk_bytes' => $account->disk_bytes !== null ? ' · '.\App\Support\Bytes::format($account->disk_bytes) : '']) }}</span>
                                        @if ($account->name !== $customer->username || $account->sites->isNotEmpty())
                                            <button type="button" wire:click="detach({{ $account->id }})" wire:confirm="{{ __('Unlink account :name and its sites from this customer? The sites stay on the server and only administrators see them.', ['name' => $account->name]) }}"
                                                    class="ml-auto flex h-7 items-center gap-1.5 rounded-md px-2 text-[12.5px] text-muted hover:bg-surface hover:text-fg">
                                                <x-icon name="unlink" class="size-3.5" />{{ __('Unlink from customer') }}
                                            </button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                            @forelse ($account->sites as $site)
                                @php $ssl = $site->sslState(); @endphp
                                <tr class="hover:bg-surface-2/60">
                                    <td class="py-3 pr-3 pl-5 font-mono text-[13px] font-medium"><a href="{{ route('sites.show', $site) }}" wire:navigate class="hover:text-accent">{{ $site->domain }}</a>@if ($site->laravelApp)<span class="ml-2 rounded-full bg-surface-2 px-2 py-0.5 font-sans text-2xs font-medium text-muted">Laravel</span>@endif</td>
                                    <td class="num px-3 py-3 text-muted">{{ $site->php_version }}</td>
                                    <td class="px-3 py-3 text-muted">{{ $ssl->label() }}</td>
                                    <td class="py-3 pr-5 pl-3">
                                        @if ($customer->isSuspended() && $site->status === \App\Enums\SiteStatus::Active)
                                            <span class="inline-flex items-center gap-1.5 rounded-full bg-warn-soft px-2 py-0.5 text-2xs font-medium text-warn"><i class="size-1.5 rounded-full bg-warn"></i>{{ __('Suspended') }}</span>
                                        @else
                                            <x-status-badge :status="$site->status" />
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="py-3 pr-5 pl-5 text-[13px] text-muted">{{ __('This account has no sites yet. Sites created for the customer appear here.') }}</td></tr>
                            @endforelse
                        </tbody>
                    @empty
                        <tbody><tr><td colspan="4" class="px-5 py-10 text-center text-muted">{{ __('The customer has no sites yet.') }}</td></tr></tbody>
                    @endforelse
                </table>
            </div>
        @else
            <form wire:submit="saveInfo" class="divide-y divide-line text-[13.5px]">
                @foreach ([
                    ['company', __('Company name'), 'text', 'organization'],
                    ['name', __('Contact person'), 'text', 'name'],
                    ['email', __('Email'), 'email', 'email'],
                    ['phone', __('Phone'), 'tel', 'tel'],
                ] as [$prop, $label, $type, $auto])
                    <div class="grid gap-1.5 px-5 py-3.5 sm:grid-cols-[12rem_minmax(0,28rem)] sm:items-center">
                        <label for="info-{{ $prop }}">{{ $label }}</label>
                        <div>
                            <input id="info-{{ $prop }}" type="{{ $type }}" wire:model="{!! e($prop) !!}" autocomplete="{{ $auto }}" class="{{ $field }} {{ $errors->has($prop) ? 'border-crit' : 'border-line' }}">
                            @error($prop) <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                            @if ($prop === 'email')<p class="mt-1.5 text-2xs text-muted">{{ __('The customer signs in to the panel with this address.') }}</p>@endif
                        </div>
                    </div>
                @endforeach
                <div class="grid gap-1.5 px-5 py-3.5 sm:grid-cols-[12rem_minmax(0,28rem)] sm:items-center">
                    <label for="info-package">{{ __('Plan') }}</label>
                    <div>
                        <select id="info-package" wire:model="packageId" class="{{ $field }} border-line px-2.5">
                            @foreach ($packages as $package)
                                <option value="{{ $package->id }}">{!! e($package->name) !!}</option>
                            @endforeach
                        </select>
                        <p class="mt-1.5 text-2xs text-muted">{{ __('The new plan\'s limits and features apply at once; existing things over the limit are not deleted.') }}</p>
                    </div>
                </div>
                <div class="grid gap-1.5 px-5 py-3.5 sm:grid-cols-[12rem_minmax(0,28rem)] sm:items-start">
                    <label for="info-disk" class="sm:pt-2">{{ __('Disk limit') }}</label>
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <select id="info-disk" wire:model.live="diskMode" class="{{ $field }} border-line px-2.5 sm:w-auto sm:min-w-56">
                                @php $packageDisk = $packages->firstWhere('id', (int) $packageId)?->limit('disk'); @endphp
                                <option value="package">{{ __('From the plan (:limit)', ['limit' => $packageDisk === null ? __('Unlimited') : \App\Support\Bytes::format($packageDisk)]) }}</option>
                                <option value="custom">{{ __('Custom for this customer') }}</option>
                                <option value="unlimited">{{ __('Unlimited') }}</option>
                            </select>
                            @if ($diskMode === 'custom')
                                <div class="flex items-center gap-2">
                                    <input id="info-disk-gb" wire:model="diskGb" inputmode="decimal" aria-label="{{ __('Disk limit (GB)') }}" class="{{ $field }} num w-28 {{ $errors->has('diskGb') ? 'border-crit' : 'border-line' }}">
                                    <span class="text-muted">GB</span>
                                </div>
                            @endif
                        </div>
                        @error('diskGb') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                        <p class="mt-1.5 text-2xs text-muted">{{ __('A limit other than the plan\'s applies to this customer only. Files, mail, databases and Laravel backups count together.') }}</p>
                    </div>
                </div>
                <div class="grid gap-1.5 px-5 py-3.5 sm:grid-cols-[12rem_minmax(0,28rem)]">
                    <label for="info-notes" class="sm:pt-2"><x-t text="Notes :part"><x-slot:part><span class="text-muted">{{ __('(only administrators see this)') }}</span></x-slot:part></x-t></label>
                    <textarea id="info-notes" wire:model="notes" rows="3" class="w-full rounded-md border bg-surface px-3 py-2 text-[13.5px] outline-none focus:border-accent {{ $errors->has('notes') ? 'border-crit' : 'border-line' }}"></textarea>
                </div>
                <div class="grid gap-1.5 px-5 py-3.5 sm:grid-cols-[12rem_minmax(0,28rem)] sm:items-center">
                    <span>{{ __('Panel sign-in') }}</span>
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="text-muted">{{ $customer->user?->isInvited() ? __('The customer has not set their password yet.') : __('The customer signs in with their own password.') }}</span>
                        <button type="button" wire:click="newInvite" class="flex h-8 items-center gap-1.5 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2">
                            <x-icon name="key-round" class="size-3.5" />{{ $customer->user?->isInvited() ? __('Regenerate activation link') : __('Password reset link') }}
                        </button>
                    </div>
                </div>
                <div class="flex justify-end px-5 py-3">
                    <button type="submit" wire:loading.attr="disabled" wire:target="saveInfo" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Save') }}</button>
                </div>
            </form>
        @endif
    </section>

    @if ($inviteLink)
        @include('livewire.customers.invite', ['link' => $inviteLink, 'close' => 'closeInvite'])
    @endif

    {{-- 暂停 --}}
    <x-modal :title="__('Suspend customer')" show="suspending" size="max-w-md">
        <form wire:submit="suspend" class="p-5 text-[13.5px]">
            <p class="font-semibold">{{ __('Suspend :customer?', ['customer' => $customer->displayName()]) }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('Their sites show an "out of service" page, incoming mail is held and mailboxes cannot be entered, Laravel queues and processes stop, and the customer cannot enter the panel. Files, mail and databases are not deleted; when activated, everything continues where it left off.') }}</p>
            <label for="reason" class="mt-4 mb-1.5 block"><x-t text="Reason :part"><x-slot:part><span class="text-muted">{{ __('(optional, the customer does not see it)') }}</span></x-slot:part></x-t></label>
            <input id="reason" wire:model="reason" placeholder="{{ __('For example: payment is late') }}" class="{{ $field }} {{ $errors->has('reason') ? 'border-crit' : 'border-line' }}">
            @error('reason') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('suspending', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-warn px-3.5 text-[13.5px] font-medium text-on-warn">{{ __('Suspend') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 删除 --}}
    <x-modal :title="__('Delete customer')" show="deleting" size="max-w-md">
        <form wire:submit="delete" class="p-5 text-[13.5px]">
            <p class="font-semibold">{{ __('Delete :customer?', ['customer' => $customer->displayName()]) }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('The customer and their panel sign-in are deleted. You can undo it from the customer list within :undo_seconds minutes; meanwhile their sites show the suspension page.', ['undo_seconds' => \App\Services\Customers\Customers::UNDO_SECONDS / 60]) }}</p>
            <label class="mt-4 flex items-start gap-2.5">
                <input type="checkbox" wire:model="deleteSites" class="mt-0.5 size-4 accent-accent">
                <span>{{ trans_choice('Also delete their sites (:count site, with mail, DNS and Laravel applications)|Also delete their sites (:count sites, with mail, DNS and Laravel applications)', $siteCount) }}<span class="block text-[12.5px] text-muted">{{ __('If you leave this unchecked, the sites stay on the server and stay live without a customer.') }}</span></span>
            </label>
            <label for="confirmName" class="mt-4 mb-1.5 block"><x-t text="Type :username to confirm"><x-slot:username><span class="font-mono font-medium">{{ $customer->username }}</span></x-slot:username></x-t></label>
            <input id="confirmName" wire:model="confirmName" autocomplete="off" spellcheck="false" class="{{ $field }} font-mono text-[13px] {{ $errors->has('confirmName') ? 'border-crit' : 'border-line' }}">
            @error('confirmName') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('deleting', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Delete') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 关联现有站点 --}}
    <x-modal :title="__('Link an existing site')" show="attaching">
        <form wire:submit="attach" class="p-5 text-[13.5px]">
            <p class="font-semibold">{{ __('Link an existing site') }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('Sites move together with their system user: when an account is linked, all of its sites become this customer\'s and count toward their plan.') }}</p>
            @if ($freeAccounts->isEmpty())
                <p class="mt-4 rounded-md bg-surface-2 px-3 py-2.5 text-[13px] text-muted">{{ __('There is no site without a customer.') }}</p>
            @else
                <label for="accountId" class="mt-4 mb-1.5 block">{{ __('System user') }}</label>
                <select id="accountId" wire:model.live="accountId" class="{{ $field }} border-line px-2.5 font-mono text-[13px]">
                    @foreach ($freeAccounts as $account)
                        <option value="{{ $account->id }}">{!! e($account->name) !!} · {{ $account->sites->first()?->domain }}{{ $account->sites->count() > 1 ? ' +'.($account->sites->count() - 1) : '' }}</option>
                    @endforeach
                </select>
                @error('accountId') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                @php $chosen = $freeAccounts->firstWhere('id', $accountId); @endphp
                @if ($chosen)
                    <p class="mt-2 text-[12.5px] text-muted"><x-t text="Sites to be moved: :sites"><x-slot:sites><span class="font-mono">{{ $chosen->sites->pluck('domain')->join(', ') }}</span></x-slot:sites></x-t></p>
                @endif
            @endif
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('attaching', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" @disabled($freeAccounts->isEmpty()) class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Link') }}</button>
            </div>
        </form>
    </x-modal>
</div>
