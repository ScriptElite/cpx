@php
    use App\Models\Backup;
    use App\Models\BackupItem;
    use App\Models\BackupTarget;
    use App\Services\Backups\BackupSettings;
    use App\Support\Badge;
    use App\Support\Bytes;
    use Illuminate\Support\Str;
    $admin = auth()->user()->is_admin;
    $field = 'h-9 rounded-md border border-line bg-surface px-3 text-[13.5px] outline-none focus:border-accent';
    $link = 'text-[13px] text-accent hover:underline whitespace-nowrap disabled:opacity-40 disabled:no-underline';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $statusBadge = fn (string $status) => match ($status) {
        'queued' => new Badge(__('Queued'), 'info', true),
        'running' => new Badge(__('Running'), 'info', true),
        'partial' => new Badge(__('Partly taken'), 'warn'),
        'failed' => new Badge(__('Failed'), 'crit'),
        default => null,
    };
    $when = fn ($t) => \App\Support\When::withTime($t);
@endphp
<div class="space-y-6">
    @if ($inSite && $filterSite)
        <x-site-header :site="$filterSite" active="backups" :tool="__('Backups')" />
    @endif
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="{{ $inSite ? 'text-[18px]' : 'text-[22px]' }} font-semibold tracking-tight">{{ __('Backups') }}</h1>
            <p class="mt-1 max-w-3xl text-[13px] text-muted">
                @if ($filterSite)
                    <x-t text="Backups of the :domain site: files, databases, email, DNS and SSL."><x-slot:domain><span class="font-mono">{{ $filterSite->domain }}</span></x-slot:domain></x-t>
                    @unless ($inSite)
                        <button type="button" wire:click="$set('siteId', 0)" class="text-accent hover:underline">{{ __('Show all') }}</button>
                    @endunless
                @elseif ($admin)
                    {{ __('Take server and site backups, restore them and manage backup destinations.') }}
                @else
                    {{ __('Backups of your sites. You can restore or download files, databases and email here.') }}
                @endif
            </p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($admin && ! $inSite)
                <button type="button" wire:click="$set('tab', 'schedule')" class="{{ $btn }}"><x-icon name="calendar-clock" />{{ __('Schedule') }}</button>
            @endif
            <button type="button" wire:click="openBackup" @disabled($busy || ($sites->isEmpty() && ! $admin)) class="{{ $primary }}">
                <x-icon name="archive" />{{ $admin ? __('Back up now') : __('Take a backup') }}
            </button>
        </div>
    </div>

    @if ($refused)
        <div class="flex items-start gap-3 rounded-xl border border-line bg-warn-soft px-5 py-3 text-[13.5px]" role="alert">
            <x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />
            <p class="flex-1">{{ $refused }}</p>
            <button type="button" wire:click="$set('refused', null)" class="text-muted hover:text-fg" aria-label="{{ __('Turn off') }}"><x-icon name="x" /></button>
        </div>
    @endif

    @if (($problems ?? []) !== [])
        <div class="rounded-xl border border-line bg-warn-soft px-5 py-3 text-[13.5px]" role="status">
            @foreach ($problems as $p)
                <p class="flex items-start gap-2.5 py-0.5"><x-icon name="triangle-alert" @class(['mt-0.5 shrink-0', 'text-crit' => $p['level'] === 'crit', 'text-warn' => $p['level'] !== 'crit']) />{{ $p['text'] }}</p>
            @endforeach
        </div>
    @endif

    @if ($busy && ! $running)
        <div wire:poll.5s hidden></div>
    @endif

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        {{-- 备份目标和计划属于服务器，而非单个站点。 --}}
        @if ($admin && ! $inSite)
            <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
                @foreach ($this::TABS as $key => $label)
                    <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="$set('tab', @js($key))"
                            @class(['-mb-px h-12 border-b-2 whitespace-nowrap', 'border-accent font-medium text-fg' => $tab === $key, 'border-transparent text-muted hover:text-fg' => $tab !== $key])>
                        {{ $label }}
                    </button>
                @endforeach
            </div>
        @endif

        @if ($tab === 'backups')
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <select wire:model.live="scope" aria-label="{{ __('Scope') }}" class="{{ $field }} px-2.5">
                    <option value="">{{ __('All backups') }}</option>
                    <option value="server">{{ __('Whole server') }}</option>
                    <option value="site">{{ __('Site backups') }}</option>
                    @if ($admin)
                        <option value="panel">{{ __('Panel (before update)') }}</option>
                    @endif
                </select>
                @if ($admin)
                    <button type="button" wire:click="openImport" class="{{ $btn }}"><x-icon name="upload" />{{ __('Import') }}</button>
                @endif
                <span class="ml-auto text-2xs text-muted num">
                    @if ($lastBackup)
                        {{ $admin ? __('Last server backup') : __('Last backup') }} {{ $when($lastBackup->finished_at) }}
                    @endif
                    @if ($admin)
                        {{ $lastBackup ? '·' : '' }} {{ $next ? __('next :next', ['next' => $when($next)]) : $summary }}
                    @endif
                </span>
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full text-[13.5px] sm:min-w-[760px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Date') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Type') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Scope') }}</th>
                            <th class="hidden px-3 py-2.5 text-right font-medium sm:table-cell">{{ __('Size') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium md:table-cell">{{ __('Destination') }}</th>
                            <th class="py-2.5 pr-5 pl-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($rows as $row)
                            @php
                                $b = $itemRows ? $row->backup : $row;
                                $status = $itemRows && $row->status === 'failed' ? 'failed' : $b->status;
                                $badge = $statusBadge($status);
                                $setSites = $itemRows ? null : $row->items->where('name', '!=', 'panel');
                            @endphp
                            <tr wire:key="b-{{ $itemRows ? 'i'.$row->id : $row->id }}" class="hover:bg-surface-2/60">
                                <td class="num py-3 pr-3 pl-5 whitespace-nowrap">
                                    {{ $when($b->created_at) }}
                                    <span class="mt-0.5 block text-2xs text-muted sm:hidden">{{ $b->typeLabel() }} · {{ $itemRows ? ($row->size ? Bytes::format($row->size) : '—') : ($b->size ? Bytes::format($b->size) : '—') }}</span>
                                </td>
                                <td class="hidden px-3 py-3 sm:table-cell">
                                    <span @class(['rounded-full px-2 py-0.5 text-2xs font-medium', 'bg-info-soft text-info' => $b->type === 'full', 'bg-surface-2 text-muted' => $b->type !== 'full'])>{{ $b->typeLabel() }}</span>
                                    <span class="mt-1 block text-2xs text-muted">{{ $b->triggerLabel() }}{{ $b->source_host ? ' · '.$b->source_host : '' }}@if ($b->trigger === 'delete' && $b->isUsable()) · {{ __('until :date', ['date' => \App\Support\When::dayMonth(app(\App\Services\Backups\Backups::class)->expiresAt($b))]) }}@endif</span>
                                </td>
                                <td class="px-3 py-3">
                                    @if (! $itemRows && $b->scope === 'panel')
                                        <x-t text="Panel :part"><x-slot:part><span class="text-2xs text-muted">{{ __('· database and settings') }}</span></x-slot:part></x-t>
                                    @elseif ($itemRows || $b->scope === 'site')
                                        <span class="font-mono text-[13px] break-all sm:break-normal">{{ $itemRows ? $row->name : $setSites->first()?->name }}</span>
                                    @else
                                        <x-t text="Whole server :part"><x-slot:part><span class="text-2xs text-muted">{{ __('· :set_sites site:items|· :set_sites sites:items', ['set_sites' => $setSites->count(), 'items' => $row->items->contains('name', 'panel') ? ' + panel' : '']) }}</span></x-slot:part></x-t>
                                    @endif
                                    @if ($badge)
                                        <span class="mt-1 block"><x-status-badge :status="$badge" /></span>
                                    @endif
                                    @if ($b->status === 'failed' && $b->error)
                                        <span class="mt-1 block max-w-md text-2xs break-words text-crit">{{ Str::limit($b->error, 160) }}</span>
                                    @elseif ($itemRows && $row->status === 'failed')
                                        <span class="mt-1 block max-w-md text-2xs break-words text-crit">{{ Str::limit($row->error, 160) }}</span>
                                    @endif
                                </td>
                                <td class="num hidden px-3 py-3 text-right whitespace-nowrap sm:table-cell">{{ ($itemRows ? $row->size : $b->size) ? Bytes::format($itemRows ? $row->size : $b->size) : '—' }}</td>
                                <td class="hidden px-3 py-3 whitespace-nowrap text-muted md:table-cell">
                                    {{ $b->destinationLabel() }}
                                    @if ($b->encrypted)
                                        <x-icon name="lock" class="ml-1 inline size-3.5" :title="__('The remote copy is encrypted')" />
                                    @endif
                                </td>
                                <td class="py-3 pr-5 pl-3 text-right">
                                    <span class="inline-flex flex-col items-end gap-y-1.5 sm:flex-row sm:flex-wrap sm:items-center sm:justify-end sm:gap-x-4 sm:gap-y-1">
                                        @if ($b->isRunning())
                                            <button type="button" wire:click="showRun('backup', {{ $b->id }})" class="{{ $link }}">{{ __('Progress') }}</button>
                                        @elseif ($b->isUsable() && $b->scope !== 'panel' && (! $itemRows || $row->status === 'succeeded'))
                                            <button type="button" wire:click="openRestore({{ $b->id }}{{ $itemRows ? ', '.$row->id : '' }})" @disabled($busy) class="{{ $link }}">{{ __('Restore') }}</button>
                                        @endif
                                        @if ($itemRows && $b->isUsable() && $row->status === 'succeeded')
                                            @if ($b->onServer())
                                                <a href="{{ route('backups.download', $row) }}" class="{{ $link }}">{{ __('Download') }}</a>
                                            @else
                                                <button type="button" wire:click="fetch({{ $b->id }})" wire:loading.attr="disabled" @disabled($busy) class="{{ $link }}" title="{{ __('The backup is only on the remote destination; it is first fetched to this server to download it') }}">{{ __('Fetch to server') }}</button>
                                            @endif
                                        @endif
                                        @if (! $itemRows || ! $b->isRunning())
                                            <button type="button" wire:click="openDetail({{ $b->id }})" class="{{ $link }}">{{ __('Detail') }}</button>
                                        @endif
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-5 py-12 text-center">
                                    <p class="font-medium">{{ __('No backups yet') }}</p>
                                    <p class="mt-1 text-[13px] text-muted">
                                        @if ($admin)
                                            {{ __('Scheduled backup :next. Use "Back up now" to take one right away.', ['next' => $next ? $when($next) : __('off')]) }}
                                        @else
                                            {{ __('Your sites are included in the server\'s scheduled backups. Use "Take a backup" to take one yourself.') }}
                                        @endif
                                    </p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($rows->total() > 0)
                <div class="num flex flex-wrap items-center gap-3 border-t border-line px-5 py-3 text-2xs text-muted">
                    <span>{{ __(':rows :item_rows · :total in total', ['rows' => $rows->total(), 'item_rows' => $itemRows ? __('archives') : __('backups'), 'total' => Bytes::format($total)]) }}@isset($quota) {{ __('· manual backups :text', ['text' => $quota['text']]) }}@endisset</span>
                    @if ($rows->hasPages())
                        <span class="ml-auto flex items-center gap-1">
                            <button type="button" wire:click="previousPage" @disabled($rows->onFirstPage()) class="h-7 rounded-md border border-line px-2.5 text-[12.5px] text-fg hover:bg-surface-2 disabled:opacity-40">{{ __('Previous') }}</button>
                            <span class="px-2">{{ __('Page :rows of :rows2', ['rows' => $rows->currentPage(), 'rows2' => $rows->lastPage()]) }}</span>
                            <button type="button" wire:click="nextPage" @disabled(! $rows->hasMorePages()) class="h-7 rounded-md border border-line px-2.5 text-[12.5px] text-fg hover:bg-surface-2 disabled:opacity-40">{{ __('Next') }}</button>
                        </span>
                    @endif
                </div>
            @endif
        @elseif ($tab === 'destinations')
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <button type="button" wire:click="openTarget" class="{{ $primary }}"><x-icon name="plus" />{{ __('Add destination') }}</button>
                <span class="ml-auto text-2xs text-muted">{{ __('Before a destination is saved, a connection and write test is run.') }}</span>
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full text-[13.5px] sm:min-w-[720px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Destination') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Address') }}</th>
                            <th class="hidden px-3 py-2.5 text-right font-medium sm:table-cell">{{ __('Used') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Status') }}</th>
                            <th class="py-2.5 pr-5 pl-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr class="hover:bg-surface-2/60">
                            <td class="py-3 pr-3 pl-5 whitespace-nowrap"><x-t text="Local disk:part"><x-slot:part><span class="mt-0.5 block text-2xs text-muted sm:hidden">/var/lib/cpx/backups</span></x-slot:part></x-t></td>
                            <td class="hidden px-3 py-3 font-mono text-[12.5px] text-muted sm:table-cell">{{ $status['path'] ?? '/var/lib/cpx/backups' }}</td>
                            <td class="num hidden px-3 py-3 text-right whitespace-nowrap sm:table-cell">
                                @if ($status)
                                    {{ Bytes::format((int) $status['used']) }} <span class="text-muted">{{ __('· :free free', ['free' => Bytes::format((int) $status['free'])]) }}</span>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-3 py-3"><x-status-badge :status="$status ? new Badge(__('Connected'), 'ok') : new Badge(__('The agent cannot be reached'), 'crit')" /></td>
                            <td class="py-3 pr-5 pl-3"></td>
                        </tr>
                        @foreach ($targets as $t)
                            <tr wire:key="t-{{ $t->id }}" class="hover:bg-surface-2/60">
                                <td class="py-3 pr-3 pl-5 whitespace-nowrap">
                                    {{ $t->name }}
                                    <span class="mt-0.5 block text-2xs text-muted">{{ $t->typeLabel() }}</span>
                                </td>
                                <td class="hidden max-w-[320px] truncate px-3 py-3 font-mono text-[12.5px] text-muted sm:table-cell" title="{{ $t->address() }}">{{ $t->address() }}</td>
                                <td class="num hidden px-3 py-3 text-right whitespace-nowrap sm:table-cell">{{ isset($usage[$t->id]) ? Bytes::format((int) $usage[$t->id]) : '—' }}</td>
                                <td class="px-3 py-3">
                                    <x-status-badge :status="match ($t->status) { 'ok' => new Badge(__('Connected'), 'ok'), 'failed' => new Badge(__('Last test failed'), 'warn'), default => new Badge(__('Not tested'), 'muted') }" />
                                    @if ($t->status === 'failed' && $t->last_error)
                                        <span class="mt-1 block max-w-xs text-2xs break-words text-muted">{{ Str::limit($t->last_error, 140) }}</span>
                                    @endif
                                </td>
                                <td class="py-3 pr-5 pl-3 text-right">
                                    <span class="inline-flex items-center gap-4">
                                        <button type="button" wire:click="testTarget({{ $t->id }})" wire:loading.attr="disabled" wire:target="testTarget({{ $t->id }})" class="h-8 rounded-md border border-line bg-surface px-3 text-[13px] whitespace-nowrap hover:bg-surface-2">{{ __('Test') }}</button>
                                        <button type="button" wire:click="openTarget({{ $t->id }})" class="{{ $link }}">{{ __('Edit') }}</button>
                                        <button type="button" wire:click="deleteTarget({{ $t->id }})" class="text-[13px] text-crit hover:underline">{{ __('Remove') }}</button>
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('Backups going to remote destinations are encrypted with AES-256 by default. Several Cpx servers can use the same bucket; each server writes to its own folder.') }}</p>
        @else
            <form wire:submit="saveSchedule" class="max-w-3xl px-5 py-5">
                <div class="divide-y divide-line text-[13.5px]">
                    <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <span>{{ __('Automatic backup') }}</span>
                        <label class="flex items-center gap-2.5"><input type="checkbox" wire:model.live="sEnabled" class="size-4 accent-accent">{{ __('On · whole server, panel included') }}</label>
                    </div>
                    <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <label for="s-freq">{{ __('Frequency') }}</label>
                        <div class="flex flex-wrap items-center gap-2">
                            <select id="s-freq" wire:model.live="sFrequency" class="{{ $field }} w-full px-2.5 sm:w-48">
                                @foreach (BackupSettings::FREQUENCIES as $k => $l)
                                    <option value="{{ $k }}">{{ __($l) }}</option>
                                @endforeach
                            </select>
                            @if ($sFrequency !== 'monthly')
                                <select wire:model="sWeekday" aria-label="{{ $sFrequency === 'daily' ? __('Full backup day') : __('Day') }}" class="{{ $field }} px-2.5">
                                    @foreach (BackupSettings::WEEKDAYS as $k => $l)
                                        <option value="{{ $k }}">{{ __($l) }}</option>
                                    @endforeach
                                </select>
                                <span class="text-[13px] text-muted">{{ $sFrequency === 'daily' ? __('full backup day') : '' }}</span>
                            @endif
                        </div>
                    </div>
                    <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <label for="s-time">{{ __('Start time') }}</label>
                        <input id="s-time" type="time" wire:model="sTime" class="{{ $field }} num w-32">
                        @error('sTime') <p class="text-[13px] text-crit sm:col-start-2">{{ $message }}</p> @enderror
                    </div>
                    @if ($sFrequency !== 'monthly')
                        <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <span>{{ __('Incremental backup') }}</span>
                            <label class="flex items-start gap-2.5"><input type="checkbox" wire:model="sIncremental" class="mt-0.5 size-4 accent-accent">
                                <span>{{ $sFrequency === 'daily' ? __('On the days after the full backup day, take only what changed') : __('The first backup of the month is full, the others only what changed') }}<span class="block text-[12.5px] text-muted">{{ __('For files and email. Databases are taken in full every time.') }}</span></span>
                            </label>
                        </div>
                    @endif
                    <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <span>{{ __('Retention') }}</span>
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                            <label class="flex items-center gap-2"><input wire:model="sKeepDaily" inputmode="numeric" class="{{ $field }} num w-16">{{ __('daily') }}</label>
                            <label class="flex items-center gap-2"><input wire:model="sKeepWeekly" inputmode="numeric" class="{{ $field }} num w-16">{{ __('weekly') }}</label>
                            <label class="flex items-center gap-2"><input wire:model="sKeepMonthly" inputmode="numeric" class="{{ $field }} num w-16">{{ __('monthly') }}</label>
                        </div>
                        @foreach (['sKeepDaily', 'sKeepWeekly', 'sKeepMonthly'] as $f)
                            @error($f) <p class="text-[13px] text-crit sm:col-start-2">{{ $message }}</p> @enderror
                        @endforeach
                        <p class="text-[12.5px] text-muted sm:col-start-2">{{ __('Manual backups stay until you delete them.') }}</p>
                    </div>
                    <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <label for="s-delete-days">{{ __('Backups before deletion') }}</label>
                        <label class="flex items-center gap-2"><input id="s-delete-days" wire:model="sDeleteDays" inputmode="numeric" class="{{ $field }} num w-16">{{ __('days') }}</label>
                        @error('sDeleteDays') <p class="text-[13px] text-crit sm:col-start-2">{{ $message }}</p> @enderror
                        <p class="text-[12.5px] text-muted sm:col-start-2">{{ __('The backup taken before a site is deleted stays on this server for this many days and can be restored from Backups.') }}</p>
                    </div>
                    <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <label for="s-target">{{ __('Destination') }}</label>
                        <div class="space-y-2">
                            <select id="s-target" wire:model.live="sTarget" class="{{ $field }} w-full px-2.5 sm:w-72">
                                <option value="">{{ __('Local disk') }}</option>
                                @foreach ($targets as $t)
                                    <option value="{{ $t->id }}">{{ $t->name }} ({{ $t->typeLabel() }})</option>
                                @endforeach
                            </select>
                            @if ($sTarget !== '')
                                <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="sKeepLocal" class="size-4 accent-accent">{{ __('Also keep the newest backup on this server') }}</label>
                            @endif
                            @if ($targets->isEmpty())
                                <p class="text-[12.5px] text-muted"><x-t text="For a remote target, add S3 or SFTP on the :tab tab."><x-slot:tab><button type="button" wire:click="$set('tab', 'destinations')" class="text-accent hover:underline">{{ __('Destinations') }}</button></x-slot:tab></x-t></p>
                            @endif
                        </div>
                    </div>
                </div>
                <details class="mt-4 text-[13.5px]" @if ($errors->has('sExclude')) open @endif>
                    <summary class="cursor-pointer text-accent">{{ __('Advanced') }}</summary>
                    <div class="mt-2 divide-y divide-line">
                        <div class="grid items-center gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <span>{{ __('Encryption') }}</span>
                            <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="sEncrypt" class="size-4 accent-accent">{{ __('Encrypt backups going to remote destinations with AES-256') }}</label>
                        </div>
                        <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <span class="sm:pt-1.5">{{ __('Encryption passphrase') }}</span>
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <code class="rounded-md bg-surface-2 px-2.5 py-1.5 font-mono text-[13px]">{{ $passphrase ?? '••••••••-••••••••-••••••••-••••••••' }}</code>
                                    <button type="button" wire:click="togglePassphrase" class="{{ $link }}">{{ $passphrase ? __('Hide') : __('Show') }}</button>
                                </div>
                                <p class="mt-1.5 text-[12.5px] text-muted">{{ __('Needed to open the backups on another server if this server is lost. Note it somewhere safe outside the panel.') }}</p>
                            </div>
                        </div>
                        <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                            <label for="s-exclude" class="sm:pt-1.5">{{ __('Excluded files') }}</label>
                            <div>
                                <textarea id="s-exclude" wire:model="sExclude" rows="3" class="w-full rounded-md border border-line bg-surface px-3 py-2 font-mono text-[13px] outline-none focus:border-accent sm:w-96"></textarea>
                                <p class="mt-1 text-[12.5px] text-muted"><x-t text="One pattern per line, for example :part."><x-slot:part><span class="font-mono">*/cache/*</span></x-slot:part></x-t></p>
                                @error('sExclude') <p class="mt-1 text-[13px] text-crit">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        @if ($allSites->isNotEmpty())
                            <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                                <span>{{ __('Sites left out of backups') }}</span>
                                <div class="grid max-h-48 gap-1.5 overflow-y-auto sm:grid-cols-2">
                                    @foreach ($allSites as $domain)
                                        <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="sSkip" value="{{ $domain }}" class="size-4 accent-accent"><span class="font-mono text-[13px]">{{ $domain }}</span></label>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                </details>
                <div class="mt-5 flex gap-2">
                    <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
                </div>
            </form>
        @endif
    </section>

    {{-- 立即备份 --}}
    <x-modal title="{{ $admin ? __('Back up now') : __('Take a backup') }}" show="backingUp" size="max-w-md">
        <form wire:submit="startBackup">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $admin ? __('Back up now') : __('Take a backup') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                @if ($admin)
                    <fieldset class="grid gap-2">
                        @foreach (['server' => [__('Whole server'), __('All sites, databases, email, DNS and the panel\'s own settings')], 'site' => [__('Single site'), __('A site\'s files, databases, email, DNS records and certificates')]] as $k => [$l, $hint])
                            <label class="flex cursor-pointer gap-3 rounded-lg border p-3 {{ $backupScope === $k ? 'border-accent bg-accent-soft' : 'border-line hover:bg-surface-2' }}">
                                <input type="radio" wire:model.live="backupScope" value="{{ $k }}" class="mt-0.5 size-4 accent-accent">
                                <span><span class="block font-medium">{{ $l }}</span><span class="mt-0.5 block text-[12.5px] text-muted">{{ $hint }}</span></span>
                            </label>
                        @endforeach
                    </fieldset>
                @endif
                @if (! $admin || $backupScope === 'site')
                    <div>
                        <label for="b-site" class="mb-1.5 block">{{ __('Site') }}</label>
                        <select id="b-site" wire:model="backupSite" class="{{ $field }} w-full px-2.5 font-mono text-[13px]">
                            @foreach ($sites as $s)
                                <option value="{{ $s->id }}">{{ $s->domain }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @error('backupSite') <p class="text-[13px] text-crit">{{ $message }}</p> @enderror
                <p class="text-[13px] text-muted">{{ __('The backup runs at low priority so it does not slow the sites down. You can close this window.') }}</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('backingUp', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Start the backup') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 恢复 --}}
    <x-modal :title="__('Restore the backup')" show="restoring">
        @isset($restoreItem)
            @php $parts = $restoreItem->restorable(); @endphp
            <form wire:submit="restore">
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Restore the backup') }}</h2>
                <div class="space-y-4 p-5 text-[13.5px]">
                    <p class="text-[13px] text-muted"><x-t text="Backup: :part"><x-slot:part><span class="num text-fg">{{ $when($restoreBackup->created_at) }} · {{ mb_strtolower($restoreBackup->typeLabel()) }} · {{ $restoreBackup->scope === 'server' ? __('whole server') : $restoreItem->name }}</span></x-slot:part></x-t></p>
                    <div>
                        <label for="r-site" class="mb-1.5 block">{{ __('Site') }}</label>
                        <select id="r-site" wire:model.live="restoreItemId" @disabled($restoreItems->count() < 2) class="{{ $field }} w-full px-2.5 font-mono text-[13px]">
                            @foreach ($restoreItems as $i)
                                <option value="{{ $i->id }}">{{ $i->name }}</option>
                            @endforeach
                        </select>
                        @if ($restoreSite === null)
                            <p class="mt-1.5 text-[13px] text-warn">{{ __('This site no longer exists. It is created again with its account:name and settings from the backup.', ['name' => isset($restoreItem->meta['account']['name']) ? ' ('.$restoreItem->meta['account']['name'].')' : '']) }}</p>
                        @endif
                    </div>
                    <fieldset>
                        <legend class="mb-1.5">{{ __('What to restore') }}</legend>
                        <div class="grid grid-cols-2 gap-2">
                            @foreach (Backup::RESTORE_PARTS as $k => $l)
                                <label @class(['flex items-center gap-2.5', 'opacity-40' => ! in_array($k, $parts, true)])>
                                    <input type="checkbox" wire:model="restoreParts" value="{{ $k }}" @disabled(! in_array($k, $parts, true)) class="size-4 accent-accent">{{ $l }}
                                </label>
                            @endforeach
                        </div>
                        @error('restoreParts') <p class="mt-2 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </fieldset>
                    @if ($restoreSite !== null)
                        <label class="flex items-start gap-2.5"><input type="checkbox" wire:model="safety" class="mt-0.5 size-4 accent-accent"><span>{{ __('Back up the current state first') }}<span class="block text-[12.5px] text-muted">{{ __('When the restore is done you can return to this state with "Undo".') }}</span></span></label>
                    @endif
                    <p class="text-[13px] text-muted">{{ __('The current state of the selected parts is replaced with the backup\'s: files and email added after the backup are deleted, databases return to their state in the backup.') }}</p>
                </div>
                <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('restoring', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit disabled:opacity-40">{{ __('Restore') }}</button>
                </div>
            </form>
        @endisset
    </x-modal>

    {{-- 详情 --}}
    @isset($detail)
        @if ($detail)
            <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" wire:key="detail-{{ $detail->id }}" @keydown.escape.window="$wire.closeDetail()">
                <div class="w-full max-w-2xl rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Backup details') }}" @click.outside="$wire.closeDetail()">
                    <div class="flex h-12 items-center justify-between border-b border-line px-5">
                        <h2 class="text-[14.5px] font-semibold">{{ match ($detail->scope) { 'server' => __('Whole-server backup'), 'panel' => __('Panel backup'), default => __('Site backup') } }} · <span class="num">{{ $when($detail->created_at) }}</span></h2>
                        <button type="button" wire:click="closeDetail" class="text-muted hover:text-fg" aria-label="{{ __('Turn off') }}"><x-icon name="x" /></button>
                    </div>
                    <div class="space-y-3 p-5 text-[13.5px]">
                        <dl class="grid grid-cols-[140px_1fr] gap-x-4 gap-y-1.5 text-[13px]">
                            <dt class="text-muted">{{ __('Type') }}</dt><dd>{{ $detail->typeLabel() }} · {{ $detail->triggerLabel() }}{{ $detail->base ? __(' · continues the :created_at backup', ['created_at' => $when($detail->base->created_at)]) : '' }}</dd>
                            <dt class="text-muted">{{ __('Destination') }}</dt><dd>{{ $detail->destinationLabel() }}{{ $detail->encrypted ? __(' · encrypted') : '' }}</dd>
                            <dt class="text-muted">{{ __('Size and duration') }}</dt><dd class="num">{{ $detail->size ? Bytes::format($detail->size) : '—' }}{{ $detail->seconds !== null ? ' · '.\Carbon\CarbonInterval::seconds($detail->seconds)->cascade()->forHumans(['short' => true]) : '' }}</dd>
                            @if ($detail->source_host)
                                <dt class="text-muted">{{ __('Taken on server') }}</dt><dd class="font-mono">{{ $detail->source_host }}</dd>
                            @endif
                            @if ($detail->error)
                                <dt class="text-muted">{{ __('Problem') }}</dt><dd class="break-words text-warn">{{ $detail->error }}</dd>
                            @endif
                        </dl>
                        <div class="max-h-80 overflow-y-auto rounded-lg border border-line">
                            <table class="w-full text-[13px]">
                                <tbody class="divide-y divide-line">
                                    @foreach ($detailItems as $i)
                                        <tr>
                                            <td class="px-3 py-2">
                                                <span @class(['font-mono' => ! $i->isPanel()])>{{ $i->isPanel() ? __('Panel (database and settings)') : $i->name }}</span>
                                                <span class="block text-2xs text-muted">{{ $i->partsLabel() ?: '—' }}{{ $i->isIncremental() ? __(' · incremental') : '' }}</span>
                                                @foreach (array_merge(array_map(fn ($w) => $w, $i->warnings ?? []), array_map(fn ($k, $v) => (BackupItem::PARTS[$k] ?? $k).': '.$v, array_keys($i->skipped ?? []), $i->skipped ?? [])) as $w)
                                                    <span class="block text-2xs break-words text-warn">{{ $w }}</span>
                                                @endforeach
                                                @if ($i->status === 'failed')
                                                    <span class="block text-2xs break-words text-crit">{{ $i->error }}</span>
                                                @endif
                                            </td>
                                            <td class="num px-3 py-2 text-right whitespace-nowrap">{{ $i->size ? Bytes::format($i->size) : '—' }}</td>
                                            <td class="px-3 py-2 text-right whitespace-nowrap">
                                                @if ($i->status === 'succeeded' && $detail->isUsable())
                                                    @if ($detail->onServer())
                                                        <a href="{{ route('backups.download', $i) }}" class="{{ $link }}">{{ __('Download') }}</a>
                                                    @endif
                                                    @if (! $i->isPanel())
                                                        <button type="button" wire:click="openRestore({{ $detail->id }}, {{ $i->id }})" @disabled($busy) class="ml-3 {{ $link }}">{{ __('Restore') }}</button>
                                                    @endif
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if ($detail->isUsable() && ! $detail->onServer())
                            <p class="text-[13px] text-muted">{{ $detail->target ? __('This backup is only on :name.', ['name' => $detail->target->name]) : __('This backup is only on the remote target.') }} <x-t text="To download, first :fetch; a restore does this by itself."><x-slot:fetch><button type="button" wire:click="fetch({{ $detail->id }})" wire:loading.attr="disabled" class="text-accent hover:underline">{{ __('bring it to the server') }}</button></x-slot:fetch></x-t></p>
                        @endif
                    </div>
                    <div class="flex items-center justify-between gap-3 border-t border-line px-5 py-3">
                        @if ($admin || ($detail->customer_id === auth()->user()->customer_id && $detail->trigger === 'manual'))
                            @if (! $detail->isRunning())
                                <button type="button" wire:click="askDelete({{ $detail->id }})" class="text-[13.5px] text-crit hover:underline">{{ __('Delete backup') }}</button>
                            @endif
                        @else
                            <span></span>
                        @endif
                        <button type="button" wire:click="closeDetail" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
                    </div>
                </div>
            </div>
        @endif
    @endisset

    {{-- 删除 --}}
    @isset($deleting)
        <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.set('deleteId', null)">
            <div class="w-full max-w-md rounded-xl border border-line bg-surface p-5 text-[13.5px] shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Delete backup') }}">
                <p class="font-semibold">{{ __('Delete the :created_at backup?', ['created_at' => $when($deleting->created_at)]) }}</p>
                <p class="mt-1 text-[13px] text-muted">
                    {{ $deleting->remote ? ($deleting->target ? __('The backup is deleted from this server and from :target.', ['target' => $deleting->target->name]) : __('The backup is deleted from this server and from the remote target.')) : __('The backup is deleted from this server.') }}
                    @if ($deletingDependents > 0)
                        {{ __(':deleting_dependents incremental backup that continues this one is deleted with it.|:deleting_dependents incremental backups that continue this one are deleted with it.', ['deleting_dependents' => $deletingDependents]) }}
                    @endif
                    {{ __('You can undo it within :undo_minutes minutes.', ['undo_minutes' => \App\Services\Backups\Backups::UNDO_MINUTES]) }}
                </p>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" wire:click="$set('deleteId', null)" class="h-9 rounded-md border border-line px-3.5 hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="button" wire:click="delete" class="h-9 rounded-md bg-crit px-3.5 font-medium text-on-crit">{{ __('Delete') }}</button>
                </div>
            </div>
        </div>
    @endisset

    {{-- 添加目标 / 编辑 --}}
    @if ($admin)
        <x-modal title="{{ $targetId ? __('Edit destination') : __('Add destination') }}" show="editingTarget">
            <form wire:submit="saveTarget">
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $targetId ? __('Edit destination') : __('Add destination') }}</h2>
                <div class="max-h-[70vh] space-y-3.5 overflow-y-auto p-5 text-[13.5px]">
                    <div class="grid grid-cols-2 gap-2">
                        @foreach (BackupTarget::TYPES as $k => $l)
                            <label class="flex cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2.5 {{ $tType === $k ? 'border-accent bg-accent-soft' : 'border-line hover:bg-surface-2' }}">
                                <input type="radio" wire:model.live="tType" value="{{ $k }}" @disabled($targetId) class="size-4 accent-accent">{{ $l }}
                            </label>
                        @endforeach
                    </div>
                    <div class="grid items-center gap-1.5 sm:grid-cols-[130px_1fr] sm:gap-3">
                        <label for="t-name">{{ __('Name') }}</label>
                        <input id="t-name" wire:model="tName" placeholder="{{ BackupTarget::isObjectType($tType) ? __('Wasabi backups') : __('Backup server') }}" class="{{ $field }} w-full">
                    </div>
                    @if (BackupTarget::isObjectType($tType))
                        <div class="grid items-center gap-1.5 sm:grid-cols-[130px_1fr] sm:gap-3">
                            @if ($tType === 's3')
                                <label for="t-provider">{{ __('Provider') }}</label>
                                <select id="t-provider" wire:model.live="tProvider" class="{{ $field }} w-full px-2.5">
                                    @foreach (BackupTarget::PROVIDERS as $k => [$l])
                                        @continue(in_array($k, ['cos', 'qiniu', 'upyun'], true))
                                        <option value="{{ $k }}">{{ $l }}</option>
                                    @endforeach
                                </select>
                            @endif
                            <label for="t-endpoint">{{ __('Endpoint') }}</label>
                            <input id="t-endpoint" wire:model="tEndpoint" placeholder="{{ $tProvider === 'aws' ? __('s3.:t_region.amazonaws.com (can be left empty)', ['t_region' => $tRegion]) : ($tProvider === 'r2' ? '<ACCOUNT_ID>.r2.cloudflarestorage.com' : 'https://minio.example.com:9000') }}" class="{{ $field }} w-full font-mono text-[13px]">
                            <label for="t-region">{{ __('Region') }}</label>
                            <input id="t-region" wire:model.live.debounce.400ms="tRegion" class="{{ $field }} w-full font-mono text-[13px]">
                            <label for="t-bucket">{{ __('Bucket') }}</label>
                            <input id="t-bucket" wire:model="tBucket" class="{{ $field }} w-full font-mono text-[13px]">
                            <label for="t-ak">{{ __('Access key') }}</label>
                            <input id="t-ak" wire:model="tAccessKey" autocomplete="off" class="{{ $field }} w-full font-mono text-[13px]">
                            <label for="t-sk">{{ __('Secret key') }}</label>
                            <input id="t-sk" type="password" wire:model="tSecretKey" autocomplete="new-password" placeholder="{{ $targetId ? __('Type to change') : '' }}" class="{{ $field }} w-full font-mono text-[13px]">
                            <span></span>
                            <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="tPathStyle" class="size-4 accent-accent">{{ __('Bucket in the address path (like MinIO)') }}</label>
                        </div>
                    @elseif ($tType === 'sftp')
                        <div class="grid items-center gap-1.5 sm:grid-cols-[130px_1fr] sm:gap-3">
                            <label for="t-host">{{ __('Server') }}</label>
                            <div class="flex gap-2">
                                <input id="t-host" wire:model="tHost" placeholder="{{ __('backup.example.com') }}" class="{{ $field }} min-w-0 flex-1 font-mono text-[13px]">
                                <input wire:model="tPort" inputmode="numeric" aria-label="{{ __('Port') }}" class="{{ $field }} num w-20">
                            </div>
                            <label for="t-user">{{ __('User') }}</label>
                            <input id="t-user" wire:model="tUser" class="{{ $field }} w-full font-mono text-[13px]">
                        </div>
                        @if ($publicKey)
                            <div class="rounded-lg border border-line bg-surface-2/60 p-3">
                                <p class="text-[13px]"><x-t text="Cpx connects to this server with its own SSH key. Add the line below to the :part file of the user on the destination server:"><x-slot:part><span class="font-mono">~/.ssh/authorized_keys</span></x-slot:part></x-t></p>
                                <div x-data class="mt-2 flex items-start gap-2">
                                    <code x-ref="k" class="min-w-0 flex-1 rounded bg-surface px-2 py-1.5 font-mono text-[12px] break-all">{{ $publicKey }}</code>
                                    <button type="button" @click="navigator.clipboard.writeText($refs.k.textContent); $dispatch('toast', { message: @js(__('Key copied.')) })" class="text-[13px] text-accent hover:underline">{{ __('Copy') }}</button>
                                </div>
                                @if ($editing?->config['fingerprint'] ?? null)
                                    <p class="mt-2 text-2xs text-muted"><x-t text="Server key: :fingerprint"><x-slot:fingerprint><span class="font-mono">{{ $editing->config['fingerprint'] }}</span></x-slot:fingerprint></x-t></p>
                                @else
                                    <p class="mt-2 text-2xs text-muted">{{ __('The server\'s own key is learned at the first test and checked on every later connection.') }}</p>
                                @endif
                            </div>
                        @endif
                    @else
                        <div class="grid items-center gap-1.5 sm:grid-cols-[130px_1fr] sm:gap-3">
                            <label for="t-host">{{ __('Server') }}</label>
                            <div class="flex gap-2">
                                <input id="t-host" wire:model="tHost" placeholder="{{ __('backup.example.com') }}" class="{{ $field }} min-w-0 flex-1 font-mono text-[13px]">
                                <input wire:model="tPort" inputmode="numeric" aria-label="{{ __('Port') }}" class="{{ $field }} num w-20">
                            </div>
                            <label for="t-user">{{ __('User') }}</label>
                            <input id="t-user" wire:model="tUser" autocomplete="off" class="{{ $field }} w-full font-mono text-[13px]">
                            <label for="t-password">{{ __('Password') }}</label>
                            <div>
                                <input id="t-password" type="password" wire:model="tPassword" autocomplete="new-password" placeholder="{{ $targetId ? __('Type to change') : '' }}" class="{{ $field }} w-full font-mono text-[13px]">
                                <p class="mt-1 text-2xs text-muted">{{ __('Stored encrypted and never shown again.') }}</p>
                            </div>
                            <span></span>
                            <div class="space-y-2">
                                <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="tPassive" class="size-4 accent-accent">{{ __('Passive mode') }}</label>
                                <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="tTLS" class="size-4 accent-accent">{{ __('Use TLS (AUTH TLS)') }}</label>
                            </div>
                        </div>
                    @endif
                    <div class="grid items-center gap-1.5 sm:grid-cols-[130px_1fr] sm:gap-3">
                        <label for="t-folder">{{ __('Folder') }}</label>
                        <input id="t-folder" wire:model="tFolder" placeholder="cpx" class="{{ $field }} w-full font-mono text-[13px]">
                        <span></span>
                        <p class="text-[12.5px] text-muted"><x-t text="Backups are written under :t_folder."><x-slot:t_folder><span class="font-mono">{{ ($tFolder !== '' ? $tFolder.'/' : '').BackupTarget::serverName() }}/</span></x-slot:t_folder></x-t></p>
                    </div>
                    @foreach (['tName', 'tType', 'tBucket', 'tRegion', 'tEndpoint', 'tAccessKey', 'tSecretKey', 'tHost', 'tPort', 'tUser', 'tPassword', 'tPassive', 'tTLS', 'tFolder'] as $f)
                        @error($f) <p class="text-[13px] break-words text-crit">{{ $message }}</p> @enderror
                    @endforeach
                </div>
                <div class="flex items-center justify-end gap-2 border-t border-line px-5 py-3">
                    <span wire:loading wire:target="saveTarget" class="mr-auto text-[13px] text-muted">{{ __('Testing the connection…') }}</span>
                    <button type="button" wire:click="$set('editingTarget', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Test and save') }}</button>
                </div>
            </form>
        </x-modal>

        {{-- 导入 --}}
        <x-modal :title="__('Import backup')" show="importing">
            <div>
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Import backup') }}</h2>
                <div class="space-y-4 p-5 text-[13.5px]">
                    <p class="text-[13px] text-muted">{{ __('Bring another Cpx server\'s backup here, or rebuild this server.') }} <a href="{{ route('sites.migrate') }}" wire:navigate class="text-accent hover:underline">{{ __('A cPanel backup? Use the Move from another server page.') }}</a></p>
                    <div class="flex gap-4 border-b border-line text-[13.5px]" role="tablist">
                        @foreach (['upload' => __('Upload file'), 'folder' => __('Import folder'), 'target' => __('From a destination')] as $k => $l)
                            <button type="button" role="tab" wire:click="$set('importFrom', @js($k))" @class(['-mb-px h-9 border-b-2 whitespace-nowrap', 'border-accent font-medium' => $importFrom === $k, 'border-transparent text-muted hover:text-fg' => $importFrom !== $k])>{{ $l }}</button>
                        @endforeach
                    </div>
                    <div>
                        <label for="i-pass" class="mb-1.5 block"><x-t text="Encryption passphrase :part"><x-slot:part><span class="text-muted">{{ __('(for encrypted backups)') }}</span></x-slot:part></x-t></label>
                        <input id="i-pass" type="password" wire:model="importPassphrase" autocomplete="off" class="{{ $field }} w-full font-mono text-[13px]">
                    </div>
                    @if ($importFrom === 'upload')
                        <div x-data="{
                                file: null, sent: 0, busy: false, error: '',
                                async send() {
                                    if (! this.file) return;
                                    this.busy = true; this.error = ''; this.sent = 0;
                                    const id = await $wire.newUpload();
                                    const size = {{ \App\Services\Backups\BackupImports::UPLOAD_CHUNK }};
                                    while (this.sent < this.file.size || this.sent === 0) {
                                        const part = this.file.slice(this.sent, this.sent + size);
                                        const r = await fetch(@js(url('/backups/upload')) + '/' + id + '?offset=' + this.sent, { method: 'POST', body: part, headers: { 'X-CSRF-TOKEN': @js(csrf_token()), 'Content-Type': 'application/octet-stream' } });
                                        const j = await r.json().catch(() => ({}));
                                        if (! r.ok) { this.error = j.error || @js(__('The upload stopped.')); this.busy = false; return; }
                                        this.sent = j.size;
                                        if (this.file.size === 0) break;
                                    }
                                    await $wire.importUpload(id);
                                    this.busy = false;
                                },
                             }">
                            <input type="file" accept=".tar,.enc" @change="file = $event.target.files[0]" class="block w-full text-[13px] file:mr-3 file:h-9 file:rounded-md file:border file:border-line file:bg-surface file:px-3 file:text-[13px] hover:file:bg-surface-2">
                            <div x-show="busy" x-cloak class="mt-3">
                                <div class="h-1.5 overflow-hidden rounded-full bg-surface-2"><div class="h-full bg-accent" :style="`width: ${file ? Math.round(sent / Math.max(file.size, 1) * 100) : 0}%`"></div></div>
                                <p class="num mt-1 text-2xs text-muted" x-text="`${Math.round(sent / 1048576)} / ${Math.round((file?.size ?? 0) / 1048576)} MB`"></p>
                            </div>
                            <p x-show="error" x-text="error" x-cloak class="mt-2 text-[13px] text-crit"></p>
                            <p class="mt-2 text-[12.5px] text-muted"><x-t text="A Cpx site archive (:part or encrypted :part2). Copy very large archives to the server and pick them from the &quot;Import folder&quot;."><x-slot:part><span class="font-mono">.tar</span></x-slot:part><x-slot:part2><span class="font-mono">.tar.enc</span></x-slot:part2></x-t></p>
                            <div class="mt-3 flex justify-end">
                                <button type="button" @click="send()" :disabled="! file || busy" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Upload and import') }}</button>
                            </div>
                        </div>
                    @elseif ($importFrom === 'folder')
                        <p class="text-[13px] text-muted"><x-t text="Copy the archives to the :part folder (for example with :part2), then pick them here."><x-slot:part><span class="font-mono">/var/lib/cpx/backups/import</span></x-slot:part><x-slot:part2><span class="font-mono">scp</span></x-slot:part2></x-t></p>
                        @isset($importError)
                            <p class="text-[13px] text-crit">{{ $importError }}</p>
                        @endisset
                        <div class="divide-y divide-line rounded-lg border border-line">
                            @forelse ($importFiles ?? [] as $f)
                                <div class="flex items-center gap-3 px-3 py-2 text-[13px]">
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate font-mono">{{ $f['file'] }}</span>
                                        <span class="block text-2xs text-muted">{{ $f['encrypted'] ? __('Encrypted') : ($f['name'] ?? '').($f['server'] ? ' · '.$f['server'] : '') }}</span>
                                    </span>
                                    <button type="button" wire:click="importFile(@js($f['file']))" wire:loading.attr="disabled" class="{{ $link }}">{{ __('Import') }}</button>
                                </div>
                            @empty
                                <p class="px-3 py-4 text-center text-[13px] text-muted">{{ __('There are no archives in the folder.') }}</p>
                            @endforelse
                        </div>
                    @else
                        @if ($importTargets->isEmpty())
                            <p class="text-[13px] text-muted"><x-t text="First add the S3 or SFTP target that holds the backups on the :tab tab."><x-slot:tab><button type="button" wire:click="$set('importing', false); $set('tab', 'destinations')" class="text-accent hover:underline">{{ __('Destinations') }}</button></x-slot:tab></x-t></p>
                        @else
                            <div class="flex gap-2">
                                <select wire:model="scanTargetId" aria-label="{{ __('Destination') }}" class="{{ $field }} min-w-0 flex-1 px-2.5">
                                    @foreach ($importTargets as $t)
                                        <option value="{{ $t->id }}">{{ $t->name }}</option>
                                    @endforeach
                                </select>
                                <button type="button" wire:click="scanTarget" wire:loading.attr="disabled" class="{{ $btn }}"><x-icon name="search" wire:loading.class="animate-pulse" wire:target="scanTarget" />{{ __('Scan') }}</button>
                            </div>
                            @error('scanTargetId') <p class="text-[13px] text-crit">{{ $message }}</p> @enderror
                            @if ($scanResults !== null)
                                <div class="max-h-64 divide-y divide-line overflow-y-auto rounded-lg border border-line">
                                    @forelse ($scanResults as $f)
                                        <div class="flex items-center gap-3 px-3 py-2 text-[13px]">
                                            <span class="min-w-0 flex-1">
                                                <span class="num block">{{ \App\Support\When::dateTime(\Illuminate\Support\Carbon::parse($f['created'])) }} · {{ $f['scope'] === 'server' ? __('whole server') : ($f['names'][0] ?? 'site') }}</span>
                                                <span class="block text-2xs text-muted"><span class="font-mono">{{ $f['server'] ?: $f['path'] }}</span> · {{ $f['incremental'] ? __('incremental') : __('full') }} · {{ Bytes::format((int) $f['size']) }}{{ $f['encrypted'] ? __(' · encrypted') : '' }}</span>
                                            </span>
                                            @if ($f['known'])
                                                <span class="text-2xs text-muted">{{ __('Listed') }}</span>
                                            @else
                                                <button type="button" wire:click="adopt(@js($f['key']))" wire:loading.attr="disabled" class="{{ $link }}">{{ __('Add to list') }}</button>
                                            @endif
                                        </div>
                                    @empty
                                        <p class="px-3 py-4 text-center text-[13px] text-muted">{{ __('No Cpx backup was found on this destination.') }}</p>
                                    @endforelse
                                </div>
                            @endif
                        @endif
                    @endif
                    @error('importPassphrase') <p class="text-[13px] break-words text-crit">{{ $message }}</p> @enderror
                    <p class="text-2xs text-muted"><x-t text="To rebuild the whole server: install the same database servers, set up email, add the backup to the list and run :part on the server."><x-slot:part><span class="font-mono">{{ __('php artisan cpx:restore-server <backup> --panel --sites') }}</span></x-slot:part></x-t></p>
                </div>
                <div class="flex justify-end border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('importing', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
                </div>
            </div>
        </x-modal>
    @endif

    {{-- 进度 --}}
    @isset($run)
        @if ($run)
            @php
                $isRestore = $runKind === 'restore';
                $title = $isRestore ? __('Restoring :domain', ['domain' => $run->domain]) : match ($run->scope) { 'server' => __('Backing up the whole server'), 'panel' => __('Backing up the panel'), default => __('Backing up :name', ['name' => $run->items->first()?->name]) };
                $doneTitle = $isRestore ? __(':domain restored', ['domain' => $run->domain]) : __('Backup taken');
            @endphp
            <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" wire:key="run-{{ $runKind }}-{{ $run->id }}">
                <div class="w-full max-w-lg rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ $title }}">
                    <div class="flex h-12 items-center border-b border-line px-5">
                        <h2 class="text-[14.5px] font-semibold">
                            @if ($run->isRunning())
                                {{ $title }}
                            @elseif (in_array($run->status, ['succeeded'], true))
                                {{ $doneTitle }}
                            @elseif ($run->status === 'partial')
                                {{ __('Backup partly taken') }}
                            @else
                                {{ $isRestore ? __('The restore could not be completed') : __('The backup could not be taken') }}
                            @endif
                        </h2>
                    </div>
                    <div class="space-y-3 p-5 text-[13.5px]">
                        @if ($run->status === 'queued')
                            <p class="flex items-center gap-2.5 text-[13px] text-muted"><x-icon name="loader-circle" class="size-4 animate-spin text-accent" />{{ __('Waiting in the queue') }}</p>
                        @endif
                        <x-run-log :run="$run->run" class="h-64" />
                        @if (in_array($run->status, ['failed', 'partial'], true) && $run->error)
                            <div class="rounded-lg border border-line {{ $run->status === 'failed' ? 'bg-crit-soft' : 'bg-warn-soft' }} p-3 text-[13px]">
                                <p class="break-words">{{ $run->error }}</p>
                            </div>
                        @endif
                        @if ($isRestore && $run->status === 'succeeded')
                            @foreach ((array) ($run->result['skipped'] ?? []) as $part => $why)
                                <p class="text-[13px] text-warn">{{ BackupItem::PARTS[$part] ?? $part }}: {{ $why }}</p>
                            @endforeach
                            @if ($run->recreated)
                                <p class="text-[13px] text-muted">{{ __('The site was created again.') }}@if ($run->site) <a href="{{ route('sites.show', $run->site_id) }}" wire:navigate class="text-accent hover:underline">{{ __('Go to the site') }}</a>@endif</p>
                            @endif
                        @endif
                    </div>
                    <div class="flex items-center justify-between gap-3 border-t border-line px-5 py-3">
                        @if ($run->isRunning())
                            <p class="text-2xs text-muted">{{ __('You can close this window; the work continues in the background.') }}</p>
                        @elseif ($isRestore && $run->status === 'succeeded' && $run->safetyBackup)
                            <button type="button" wire:click="undoRestore({{ $run->id }})" class="text-[13.5px] text-accent hover:underline">{{ __('Undo') }}</button>
                        @else
                            <span></span>
                        @endif
                        <button type="button" wire:click="closeRun" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
                    </div>
                </div>
            </div>
        @endif
    @endisset
</div>
