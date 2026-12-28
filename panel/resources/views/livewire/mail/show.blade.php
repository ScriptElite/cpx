@php
    use App\Enums\MailDomainStatus;
    use App\Support\Bytes;
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $closed = $domain->status === MailDomainStatus::Deleting;
    $quotaChoices = $quotas;
    if (! isset($quotaChoices[$mbQuota])) {
        $quotaChoices = [$mbQuota => Bytes::format($mbQuota * 1048576)] + $quotaChoices;
    }
    $needsRecords = collect($records)->contains(fn ($r) => in_array($r['zone'], ['missing', 'different'], true));
@endphp
<div class="space-y-6">
    {{-- 代理处理域名期间持续刷新。 --}}
    @if ($domain->status->isBusy())
        <div wire:poll.2s="refreshStatus" hidden></div>
    @endif

    {{-- 标题；位于站点内部时，改由站点页头置于上方。 --}}
    @if ($siteId === null)
        <div>
            <nav class="flex items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
                <a href="{{ route('mail.index') }}" wire:navigate class="flex items-center gap-1 hover:text-accent"><x-icon name="arrow-left" class="size-3.5" />{{ __('Email') }}</a>
                <x-icon name="chevron-right" class="size-3.5" />
                <span class="font-mono text-fg">{{ $domain->name }}</span>
            </nav>
            <div class="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
                <div class="flex min-w-0 items-center gap-3">
                    <h1 class="truncate font-mono text-[22px] font-semibold tracking-tight">{{ $domain->name }}</h1>
                    <x-status-badge :status="$domain->status" />
                </div>
                @if ($domain->site)
                    <a href="{{ route('sites.show', $domain->site) }}" wire:navigate class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2">
                        <x-icon name="globe" />{{ __('Go to the site') }}
                    </a>
                @endif
            </div>
            <p class="mt-1 text-[13px] text-muted">{{ __('Manage this domain\'s mailboxes, forwarders and mail settings.') }}</p>
        </div>
    @endif

    @if (auth()->user()->is_admin)
        @include('livewire.mail.server-state')
    @endif

    @if ($closed)
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-info"></span>
            <x-icon name="loader-circle" class="animate-spin text-info" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('Email was turned off for this domain') }}</p>
                <p class="mt-0.5 text-[13px] text-muted">{{ __('Mail is no longer received. The mailboxes and the mail in them are deleted around :undo_seconds.', ['undo_seconds' => \App\Support\When::time($domain->disabled_at?->addSeconds(\App\Services\Mail\MailDomains::UNDO_SECONDS))]) }}</p>
            </div>
            <button type="button" wire:click="undoDisable" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">
                <x-icon name="rotate-ccw" class="size-3.5" />{{ __('Undo') }}
            </button>
        </div>
    @elseif ($domain->status === MailDomainStatus::Failed)
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-crit"></span>
            <x-icon name="triangle-alert" class="text-crit" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('The last change could not be applied to the mail server. The server keeps running with the previous settings.') }}</p>
                <p class="mt-0.5 font-mono text-[12.5px] break-words text-muted">{{ $domain->last_error }}</p>
            </div>
            <button type="button" wire:click="retry" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">
                <x-icon name="refresh-cw" class="size-3.5" />{{ __('Try again') }}
            </button>
        </div>
    @endif

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
            @foreach (['mailboxes' => __('Mailboxes'), 'forwarders' => __('Forwarders'), 'traffic' => __('Mail traffic'), 'settings' => __('Mail settings')] as $key => $label)
                <button type="button" role="tab" wire:click="$set('tab', @js($key))" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                        class="-mb-px h-12 border-b-2 whitespace-nowrap {{ $tab === $key ? 'border-accent font-medium text-fg' : 'border-transparent text-muted hover:text-fg' }}">{{ $label }}</button>
            @endforeach
        </div>

        @if ($tab === 'mailboxes')
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <button type="button" wire:click="openCreate" @disabled($closed) class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">
                    <x-icon name="plus" />{{ __('Create mailbox') }}
                </button>
                <button type="button" wire:click="deleteSelected" @disabled($selected === [])
                        class="h-9 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2 disabled:cursor-not-allowed disabled:opacity-40">
                    {{ __('Delete') }}{{ $selected ? ' ('.count($selected).')' : '' }}
                </button>
                @if ($webmail)
                    <a href="{{ $webmail }}" target="_blank" rel="noopener" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2">
                        <x-icon name="external-link" />{{ __('Webmail') }}
                    </a>
                @endif
                <label class="relative ml-auto w-full sm:w-56">
                    <span class="sr-only">{{ __('Search mailboxes') }}</span>
                    <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
                    <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search') }}"
                           class="h-9 w-full rounded-md border border-transparent bg-surface-2 pr-3 pl-9 text-[13.5px] outline-none focus:border-accent focus:bg-surface">
                </label>
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[760px] text-[13.5px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="w-10 py-2.5 pl-5"><span class="sr-only">{{ __('Select') }}</span></th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Address') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Usage') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Forwarding') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Auto-reply') }}</th>
                            <th class="w-28 px-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($mailboxes as $m)
                            @php $pct = $m->usagePercent(); @endphp
                            <tr wire:key="box-{{ $m->id }}" class="hover:bg-surface-2/60">
                                <td class="py-3 pl-5"><input type="checkbox" wire:model.live="selected" value="{{ $m->id }}" aria-label="{{ __('Select :m', ['m' => $m->address()]) }}" class="size-4 accent-accent"></td>
                                <td class="px-3 py-3 font-mono text-[13px]">
                                    <button type="button" wire:click="openEdit({{ $m->id }})" class="text-left font-medium hover:text-accent">{!! e($m->name.'@'.$domain->name) !!}</button>
                                </td>
                                <td class="px-3 py-3">
                                    <div class="flex items-center gap-2.5">
                                        @if ($pct !== null)
                                            <span class="h-1.5 w-20 overflow-hidden rounded-full bg-surface-2"><span @class(['block h-full rounded-full', 'bg-ok' => $pct < 80, 'bg-warn' => $pct >= 80 && $pct < 95, 'bg-crit' => $pct >= 95]) style="width: {{ max($pct, 2) }}%"></span></span>
                                        @endif
                                        <span class="num text-[13px] whitespace-nowrap text-muted">
                                            {{ $m->usage_bytes === null ? '—' : Bytes::format($m->usage_bytes) }} / {{ $m->quota_mb === 0 ? __('unlimited') : Bytes::format($m->quota_mb * 1048576) }}
                                        </span>
                                    </div>
                                </td>
                                <td class="max-w-56 truncate px-3 py-3 font-mono text-[13px] text-muted" title="{{ implode(', ', $m->forward_to) }}">
                                    {{ $m->forward_to ? implode(', ', $m->forward_to) : '—' }}
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap text-muted">
                                    @if ($m->autoreplyActive())
                                        {{ __('On:until', ['until' => ! empty($m->autoreply['until']) ? __(', until :until', ['until' => \App\Support\When::date(\Illuminate\Support\Carbon::parse($m->autoreply['until']))]) : '']) }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-3 py-3 text-right whitespace-nowrap">
                                    @if ($webmail && ! $closed)
                                        <a href="{{ route('mail.webmail', $m) }}" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-[13px] text-muted hover:text-fg" title="{{ __('Open webmail as :m', ['m' => $m->address()]) }}">
                                            {{ __('Webmail') }}<x-icon name="external-link" class="size-3.5" />
                                        </a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-5 py-10 text-center">
                                    @if ($search !== '')
                                        <p class="text-muted">{{ __('No mailboxes match your search.') }}</p>
                                    @else
                                        <p class="font-medium">{{ __('No mailboxes yet') }}</p>
                                        <p class="mt-1 text-[13px] text-muted"><x-t text="Create the first mailbox, for example :name."><x-slot:name><span class="font-mono">{{ __('info') }}{{ '@'.$domain->name }}</span></x-slot:name></x-t></p>
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="num border-t border-line px-5 py-3 text-2xs text-muted">{{ __(':mailbox_count mailbox|:mailbox_count mailboxes', ['mailbox_count' => $mailboxCount]) }}</p>
        @elseif ($tab === 'forwarders')
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <button type="button" wire:click="openForwarder" @disabled($closed) class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">
                    <x-icon name="plus" />{{ __('Add forwarder') }}
                </button>
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[640px] text-[13.5px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('From address') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Forwarded to') }}</th>
                            <th class="w-36 px-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($forwarders as $f)
                            <tr wire:key="fwd-{{ $f->id }}" class="hover:bg-surface-2/60">
                                <td class="py-3 pr-3 pl-5 font-mono text-[13px]">
                                    @if ($f->isCatchAll())
                                        *{{ '@'.$domain->name }} <span class="font-sans text-2xs text-muted">{{ __('all unknown addresses') }}</span>
                                    @else
                                        {{ $domain->address($f->name) }}
                                    @endif
                                </td>
                                <td class="px-3 py-3 font-mono text-[13px]">{{ implode(', ', $f->destinations) }}</td>
                                <td class="px-3 py-3 text-right whitespace-nowrap">
                                    <button type="button" wire:click="openForwarder({{ $f->id }})" class="text-[13px] text-muted hover:text-fg">{{ __('Edit') }}</button>
                                    <button type="button" wire:click="deleteForwarder({{ $f->id }})" class="ml-3 text-[13px] text-muted hover:text-crit">{{ __('Delete') }}</button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="px-5 py-10 text-center">
                                    <p class="font-medium">{{ __('No forwarders') }}</p>
                                    <p class="mt-1 text-[13px] text-muted">{{ __('A forwarder passes the mail sent to an address on to other addresses without opening a mailbox.') }}</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('To forward a mailbox\'s mail too, open the mailbox and fill in the "Forwarding" field.') }}</p>
        @elseif ($tab === 'traffic')
            @php $num = fn (int $n) => \App\Support\Num::format($n, 0); @endphp
            <div class="border-b border-line px-5 py-3 text-[13.5px]">
                <p class="num text-muted">
                    <x-t text="Last 30 days: :received received · :sent sent · :rejected rejected · :bounced bounced"><x-slot:received><span class="font-semibold text-fg">{{ $num($traffic['totals']['received']) }}</span></x-slot:received><x-slot:sent><span class="font-semibold text-fg">{{ $num($traffic['totals']['sent']) }}</span></x-slot:sent><x-slot:rejected><span @class(['font-semibold', 'text-fg' => ! $traffic['totals']['rejected'], 'text-warn' => $traffic['totals']['rejected'] > 0])>{{ $num($traffic['totals']['rejected']) }}</span></x-slot:rejected><x-slot:bounced><span @class(['font-semibold', 'text-fg' => ! $traffic['totals']['bounced'], 'text-warn' => $traffic['totals']['bounced'] > 0])>{{ $num($traffic['totals']['bounced']) }}</span></x-slot:bounced></x-t>
                </p>
            </div>
            <div class="max-h-[60vh] overflow-auto">
                <table class="w-full min-w-[560px] text-[13.5px]">
                    <thead class="sticky top-0 bg-surface">
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Day') }}</th>
                            @foreach (\App\Services\Stats\MailTraffic::COUNTS as $label)
                                <th class="px-3 py-2.5 text-right font-medium last:pr-5">{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($traffic['days'] as $day)
                            <tr wire:key="mail-day-{{ $day['day']->toDateString() }}" class="hover:bg-surface-2/60">
                                <td class="num py-2.5 pr-3 pl-5">{{ \App\Support\When::date($day['day']) }} <span class="text-2xs text-muted">{{ $day['day']->locale(app()->getLocale())->isoFormat('dddd') }}</span></td>
                                @foreach (array_keys(\App\Services\Stats\MailTraffic::COUNTS) as $c)
                                    <td @class(['num px-3 py-2.5 text-right last:pr-5', 'text-muted' => $day[$c] === 0])>{{ $num($day[$c]) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('Counted from the mail server\'s log and updated every minute. Rejected: messages the server did not accept because of spam or an unknown recipient. Bounced: outgoing messages the other server sent back.') }}</p>
        @else
            <form wire:submit="saveSettings" class="max-w-3xl px-5 py-5 text-[13.5px]">
                <div class="divide-y divide-line">
                    <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <span>{{ __('Spam filter') }}</span>
                        <div>
                            <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="spamFilter" @disabled($closed) class="size-4 accent-accent">{{ __('Move mail marked as spam to the Junk folder') }}</label>
                            <p class="mt-1 ml-[26px] text-2xs text-muted">{{ __('An Rspamd score of 6 or more counts as spam. 15 or more is always rejected.') }}</p>
                        </div>
                    </div>
                    <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <span>{{ __('DNS records') }}</span>
                        <div>
                            <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="manageDns" @disabled($closed) class="size-4 accent-accent">{{ __('Let Cpx manage the MX, SPF, DKIM and DMARC records') }}</label>
                            <p class="mt-1 ml-[26px] text-2xs text-muted">{{ __('Missing records are written to the domain\'s DNS zone on this server; records you changed are not touched.') }}</p>
                        </div>
                    </div>
                </div>
                <div class="mt-5">
                    <button type="submit" @disabled($closed) class="h-9 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Save') }}</button>
                </div>
            </form>

            <div class="border-t border-line">
                <div class="flex flex-wrap items-center gap-2 px-5 py-3">
                    <h2 class="text-[14px] font-semibold">{{ __('DNS records for mail') }}</h2>
                    <span class="text-[13px] text-muted">
                        @if ($zone)
                            <x-t text="· in the :name zone"><x-slot:name><a href="{{ route('dns.show', $zone) }}" wire:navigate class="font-mono hover:text-accent">{{ $zone->name }}</a></x-slot:name></x-t>
                        @else
                            {{ __('· DNS is not on this server; add the records at the domain\'s DNS provider') }}
                        @endif
                    </span>
                    <div class="ml-auto flex gap-2">
                        <button type="button" wire:click="recheckDns" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">
                            <x-icon name="refresh-cw" class="size-3.5" />{{ __('Check again') }}
                        </button>
                        @if ($zone && $needsRecords && ! $closed)
                            <button type="button" wire:click="fixDns" class="flex h-8 items-center gap-2 rounded-md bg-accent px-3 text-[13px] font-medium text-accent-fg hover:brightness-110">{{ __('Write the recommended records') }}</button>
                        @endif
                    </div>
                </div>
                <div class="relative overflow-x-auto">
                    <table class="w-full min-w-[760px] table-fixed text-[13.5px]">
                        <thead>
                            <tr class="border-y border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                                <th class="w-56 py-2.5 pr-3 pl-5 font-medium">{{ __('Entry') }}</th>
                                <th class="w-[28%] px-3 py-2.5 font-medium">{{ __('Name') }}</th>
                                <th class="w-20 px-3 py-2.5 font-medium">{{ __('Type') }}</th>
                                <th class="px-3 py-2.5 font-medium">{{ __('Value') }}</th>
                                <th class="w-28 py-2.5 pr-5 pl-3 font-medium">{{ __('Status') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($records as $r)
                                <tr wire:key="dns-{{ $r['key'] }}">
                                    <td class="py-3 pr-3 pl-5">{{ $r['label'] }}</td>
                                    <td class="truncate px-3 py-3 font-mono text-[13px]" title="{{ $r['name'] }}">{{ $r['name'] }}</td>
                                    <td class="px-3 py-3"><span class="rounded border border-line bg-surface-2 px-2 py-0.5 font-mono text-2xs font-medium">{{ $r['type'] }}</span></td>
                                    <td class="px-3 py-3">
                                        <div class="flex items-center gap-2" x-data>
                                            <span class="block min-w-0 truncate font-mono text-[13px]" title="{{ $r['value'] }}">{{ $r['value'] }}</span>
                                            <button type="button" @click="navigator.clipboard?.writeText(@js($r['value']))" class="shrink-0 text-muted hover:text-fg" aria-label="{{ __('Copy the value') }}"><x-icon name="copy" class="size-3.5" /></button>
                                        </div>
                                        @if ($r['zone'] === 'different')
                                            <p class="mt-0.5 truncate text-2xs text-muted" title="{{ implode(', ', $r['current']) }}"><x-t text="In the zone: :current"><x-slot:current><span class="font-mono">{{ implode(', ', $r['current']) }}</span></x-slot:current></x-t></p>
                                        @elseif ($r['zone'] === 'written' && $r['public'] === false)
                                            <p class="mt-0.5 text-2xs text-muted">{{ __('In the zone; external DNS does not see it yet.') }}</p>
                                        @endif
                                    </td>
                                    <td class="py-3 pr-5 pl-3"><x-status-badge :status="$r['badge']" /></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="border-t border-line px-5 py-3 text-2xs text-muted">
                    {{ __('Written: the record is in this server\'s DNS. Propagated: external DNS sees the same value too. Different: there is another value you entered for the same name.') }}
                </p>
            </div>

            <details class="border-t border-line px-5 py-3 text-[13.5px]">
                <summary class="cursor-pointer text-[13px] text-accent">{{ __('Email client settings') }}</summary>
                @if ($hostname)
                    <dl class="mt-3 grid max-w-xl grid-cols-[110px_1fr] gap-y-2 text-[13px]">
                        <dt class="text-muted">{{ __('Username') }}</dt><dd><x-t text="The full email address, for example :name"><x-slot:name><span class="font-mono">{{ __('info') }}{{ '@'.$domain->name }}</span></x-slot:name></x-t></dd>
                        <dt class="text-muted">{{ __('IMAP') }}</dt><dd class="font-mono">{{ $hostname }} · 993 · SSL/TLS</dd>
                        <dt class="text-muted">{{ __('POP3') }}</dt><dd class="font-mono">{{ $hostname }} · 995 · SSL/TLS</dd>
                        <dt class="text-muted">{{ __('SMTP') }}</dt><dd class="font-mono">{{ $hostname }} · 465 · SSL/TLS <span class="font-sans text-muted">{{ __('or 587 · STARTTLS') }}</span></dd>
                    </dl>
                    <p class="mt-2 text-2xs text-muted">{{ __('Thunderbird and Outlook find these settings from the address themselves.') }}</p>
                @else
                    <p class="mt-2 text-[13px] text-muted">{{ __('The mail server\'s name has not been entered yet.') }}</p>
                @endif
            </details>

            @unless ($closed)
                <div class="flex flex-wrap items-center gap-3 border-t border-line px-5 py-4 text-[13.5px]">
                    <div class="min-w-0 flex-1">
                        <p class="font-medium">{{ __('Turn off email') }}</p>
                        <p class="text-[13px] text-muted">{{ __('No mail arrives for this domain; the mailboxes are deleted with their mail after :undo_seconds minutes.', ['undo_seconds' => intdiv(\App\Services\Mail\MailDomains::UNDO_SECONDS, 60)]) }}</p>
                    </div>
                    <button type="button" wire:click="$set('disabling', true)" class="h-9 rounded-md border border-line px-3.5 text-crit hover:bg-surface-2">{{ __('Turn off email') }}</button>
                </div>
            @endunless
        @endif
    </section>

    {{-- 邮箱 --}}
    <x-modal :title="__('Mailbox')" show="editingMailbox">
        <form wire:submit="saveMailbox">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $mailboxId ? __('Edit mailbox') : __('Create mailbox') }}</h2>
            <div class="max-h-[70vh] space-y-4 overflow-y-auto p-5 text-[13.5px]">
                <div>
                    <label for="mbName" class="mb-1.5 block">{{ __('Email address') }}</label>
                    @if ($mailboxId)
                        <p class="font-mono text-[13px]">{!! e($mbName.'@'.$domain->name) !!}</p>
                    @else
                        <div class="flex">
                            <input id="mbName" wire:model="mbName" required placeholder="{{ __('name') }}" autocomplete="off" spellcheck="false"
                                   class="h-9 min-w-0 flex-1 rounded-l-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('mbName') ? 'border-crit' : 'border-line' }}">
                            <span class="flex h-9 items-center rounded-r-md border border-l-0 border-line bg-surface-2 px-3 font-mono text-[13px] text-muted">{{ '@'.$domain->name }}</span>
                        </div>
                        @error('mbName') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    @endif
                </div>
                <div>
                    <label for="mbPassword" class="mb-1.5 block">{{ $mailboxId ? __('New password') : __('Password') }}</label>
                    <div class="flex gap-2">
                        <input id="mbPassword" wire:model="mbPassword" type="text" autocomplete="new-password" spellcheck="false" @if (! $mailboxId) required @endif
                               placeholder="{{ $mailboxId ? __('Leave empty if you do not want to change it') : '' }}"
                               class="{{ $field }} font-mono {{ $errors->has('mbPassword') ? 'border-crit' : 'border-line' }}">
                        <button type="button" wire:click="generatePassword" class="h-9 shrink-0 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2">{{ __('Create') }}</button>
                    </div>
                    @error('mbPassword')
                        <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                    @else
                        <p class="mt-1.5 text-2xs text-muted">{{ __('Note the password now; Cpx does not keep passwords, it only checks them.') }}</p>
                    @enderror
                </div>
                <div>
                    <label for="mbQuota" class="mb-1.5 block">{{ __('Quota') }}</label>
                    <select id="mbQuota" wire:model.number="mbQuota" class="h-9 w-full rounded-md border border-line bg-surface px-2.5">
                        @foreach ($quotaChoices as $mb => $label)
                            <option value="{{ $mb }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($mailboxId)
                    <div>
                        <label for="mbForward" class="mb-1.5 block">{{ __('Forwarding') }}</label>
                        <textarea id="mbForward" wire:model="mbForward" rows="2" spellcheck="false" placeholder="{{ __('other@example.com') }}"
                                  class="w-full rounded-md border bg-surface px-3 py-2 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('mbForward') ? 'border-crit' : 'border-line' }}"></textarea>
                        @error('mbForward')
                            <p class="mt-1 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1 text-2xs text-muted">{{ __('A copy of every incoming message is sent to these addresses. One address per line.') }}</p>
                        @enderror
                        <label class="mt-2 flex items-center gap-2.5 text-[13px]"><input type="checkbox" wire:model="mbKeepCopy" class="size-4 accent-accent">{{ __('Also keep a copy of the mail in this mailbox') }}</label>
                    </div>
                    <div x-data="{ on: $wire.entangle('mbAutoreply') }">
                        <label class="flex items-center gap-2.5"><input type="checkbox" x-model="on" class="size-4 accent-accent">{{ __('Auto-reply') }}</label>
                        <div x-show="on" x-cloak class="mt-3 space-y-3 border-l-2 border-line pl-4">
                            <div>
                                <label for="mbSubject" class="mb-1 block text-[13px]">{{ __('Subject') }}</label>
                                <input id="mbSubject" wire:model="mbSubject" placeholder="{{ __('I am on leave') }}" class="{{ $field }} {{ $errors->has('mbSubject') ? 'border-crit' : 'border-line' }}">
                            </div>
                            <div>
                                <label for="mbBody" class="mb-1 block text-[13px]">{{ __('Reply') }}</label>
                                <textarea id="mbBody" wire:model="mbBody" rows="4" class="w-full rounded-md border bg-surface px-3 py-2 text-[13px] outline-none focus:border-accent {{ $errors->has('mbBody') ? 'border-crit' : 'border-line' }}"></textarea>
                                @error('mbBody') <p class="mt-1 text-[13px] text-crit">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="mbUntil" class="mb-1 block text-[13px]">{{ __('Last day') }}</label>
                                <input id="mbUntil" type="date" wire:model="mbUntil" class="h-9 rounded-md border bg-surface px-3 text-[13px] {{ $errors->has('mbUntil') ? 'border-crit' : 'border-line' }}">
                                @error('mbUntil')
                                    <p class="mt-1 text-[13px] text-crit">{{ $message }}</p>
                                @else
                                    <p class="mt-1 text-2xs text-muted">{{ __('If left empty, it replies until turned off. At most one reply a day goes to the same sender.') }}</p>
                                @enderror
                            </div>
                        </div>
                    </div>
                @endif
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('editingMailbox', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="saveMailbox" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ $mailboxId ? __('Save') : __('Create') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 转发器 --}}
    <x-modal :title="__('Forwarder')" show="editingForwarder">
        <form wire:submit="saveForwarder">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $forwarderId ? __('Edit forwarder') : __('Add forwarder') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <div>
                    <label for="fwName" class="mb-1.5 block">{{ __('From address') }}</label>
                    @if ($forwarderId)
                        <p class="font-mono text-[13px]">{{ $fwCatchAll ? '*' : $fwName }}{{ '@'.$domain->name }}</p>
                    @else
                        <div class="flex">
                            <input id="fwName" wire:model="fwName" placeholder="{{ __('sales') }}" autocomplete="off" spellcheck="false" @disabled($fwCatchAll)
                                   class="h-9 min-w-0 flex-1 rounded-l-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent disabled:opacity-40 {{ $errors->has('fwName') ? 'border-crit' : 'border-line' }}">
                            <span class="flex h-9 items-center rounded-r-md border border-l-0 border-line bg-surface-2 px-3 font-mono text-[13px] text-muted">{{ '@'.$domain->name }}</span>
                        </div>
                        <label class="mt-2 flex items-center gap-2.5 text-[13px]"><input type="checkbox" wire:model.live="fwCatchAll" class="size-4 accent-accent">{{ __('All unknown addresses on this domain (catch-all)') }}</label>
                        @error('fwName') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    @endif
                </div>
                <div>
                    <label for="fwTo" class="mb-1.5 block">{{ __('Addresses to send to') }}</label>
                    <textarea id="fwTo" wire:model="fwTo" rows="3" spellcheck="false" placeholder="ali{{ '@'.$domain->name }}"
                              class="w-full rounded-md border bg-surface px-3 py-2 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('fwTo') ? 'border-crit' : 'border-line' }}"></textarea>
                    @error('fwTo')
                        <p class="mt-1 text-[13px] text-crit">{{ $message }}</p>
                    @else
                        <p class="mt-1 text-2xs text-muted">{{ __('One address per line. Addresses on other domains are fine too.') }}</p>
                    @enderror
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('editingForwarder', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 关闭电子邮件 --}}
    <x-modal :title="__('Turn off email')" show="disabling" size="max-w-md">
        <div class="p-5 text-[13.5px]">
            <p class="font-semibold"><x-t text="Turn off email for :name?"><x-slot:name><span class="font-mono">{{ $domain->name }}</span></x-slot:name></x-t></p>
            <p class="mt-1 text-[13px] text-muted">
                {{ __('No mail arrives for this domain and :mailbox_count mailbox cannot sign in. The mailboxes and their mail can be brought back within :undo_seconds minutes, then they are deleted. The MX, SPF, DKIM and DMARC records Cpx wrote are removed too.|No mail arrives for this domain and :mailbox_count mailboxes cannot sign in. The mailboxes and their mail can be brought back within :undo_seconds minutes, then they are deleted. The MX, SPF, DKIM and DMARC records Cpx wrote are removed too.', ['mailbox_count' => $mailboxCount, 'undo_seconds' => intdiv(\App\Services\Mail\MailDomains::UNDO_SECONDS, 60)]) }}
            </p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('disabling', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="disable" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Turn off email') }}</button>
            </div>
        </div>
    </x-modal>
</div>
