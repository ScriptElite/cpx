@php
    $field = 'h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent';
    $row = 'grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6';
    $uptime = function (?int $s) {
        if ($s === null) {
            return '—';
        }
        $d = intdiv($s, 86400);
        $h = intdiv($s % 86400, 3600);

        return $d > 0 ? __(':d days :h hours', ['d' => $d, 'h' => $h]) : __(':h hours :s minutes', ['h' => $h, 's' => intdiv($s % 3600, 60)]);
    };
@endphp
<x-settings-page current="settings.server" :title="__('Server')" :description="__('The server\'s name, logs, disk quota, addresses and hardware.')">
    @if ($agentError)
        <div class="rounded-xl border border-line bg-crit-soft px-5 py-4 text-[13.5px]"><p class="font-medium text-crit">{{ $agentError }}</p></div>
    @endif

    <section class="rounded-xl border border-line bg-surface">
        <form wire:submit="save" class="max-w-3xl px-5 py-5 text-[13.5px]">
            <div class="divide-y divide-line">
                <div class="{{ $row }}">
                    <label for="server-hostname" class="sm:pt-2">{{ __('Server name') }}</label>
                    <div>
                        <input id="server-hostname" wire:model="hostname" spellcheck="false" autocomplete="off" placeholder="{{ __('srv-sh-01.example.com') }}"
                               class="{{ $field }} sm:w-80 {{ $errors->has('hostname') ? 'border-crit' : 'border-line' }}">
                        @error('hostname')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('The server\'s own name (hostname). It is separate from the panel\'s and the mail server\'s addresses; those are in the General and Email settings.') }}</p>
                        @enderror
                    </div>
                </div>
                <div class="{{ $row }}">
                    <label for="server-log-days" class="sm:pt-2">{{ __('Keep logs for') }}</label>
                    <div>
                        <select id="server-log-days" wire:model.number="logDays" class="{{ str_replace('font-mono', '', $field) }} sm:w-48 {{ $errors->has('logDays') ? 'border-crit' : 'border-line' }}">
                            @foreach ($logDayOptions as $days)
                                <option value="{{ $days }}">{{ trans_choice(':count day|:count days', $days) }}</option>
                            @endforeach
                        </select>
                        @error('logDays')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('The sites\' access, error and PHP logs and the logs of the panel and webmail are rotated and compressed every night. Logs older than this are deleted.') }}</p>
                        @enderror
                    </div>
                </div>
                @php
                    $qs = $quota['status'];
                    $qState = $quota['enabling'] ? 'enabling' : ($quota['broken'] ? 'broken' : (($qs['state'] ?? 'unknown') === 'on' ? ($quota['wanted'] ? 'on' : 'warn_only') : ($qs['state'] ?? 'unknown')));
                    [$qTone, $qLabel] = match ($qState) {
                        'enabling' => ['info', __('Turning on')],
                        'on' => ['ok', __('Applying')],
                        'warn_only' => ['muted', __('Warning only')],
                        'broken' => ['crit', __('Not running')],
                        'unsupported' => ['warn', __('Not available on this server')],
                        'off' => ['muted', __('Off')],
                        default => ['muted', __('Not checked')],
                    };
                    $qWhere = isset($qs['mount']) ? $qs['mount'].' · '.($qs['fstype'] ?? '').' · '.($qs['device'] ?? '') : null;
                    $qButton = 'flex h-8 items-center gap-1.5 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2';
                @endphp
                <div class="{{ $row }}">
                    <span class="sm:pt-1">{{ __('Disk quota') }}</span>
                    <div @if ($qState === 'enabling') wire:poll.3s @endif>
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                            <span @class(['inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-2xs font-medium', 'bg-ok-soft text-ok' => $qTone === 'ok', 'bg-warn-soft text-warn' => $qTone === 'warn', 'bg-crit-soft text-crit' => $qTone === 'crit', 'bg-info-soft text-info' => $qTone === 'info', 'bg-surface-2 text-muted' => $qTone === 'muted'])>
                                @if ($qState === 'enabling')<x-icon name="loader-circle" class="size-3 animate-spin" />@else<i @class(['size-1.5 rounded-full', 'bg-ok' => $qTone === 'ok', 'bg-warn' => $qTone === 'warn', 'bg-crit' => $qTone === 'crit', 'bg-muted' => $qTone === 'muted', 'bg-info' => $qTone === 'info'])></i>@endif{{ $qLabel }}
                            </span>
                            @if ($qWhere && in_array($qState, ['on', 'warn_only', 'off', 'broken'], true))
                                <span class="font-mono text-[12.5px] text-muted">{{ $qWhere }}</span>
                            @endif
                            <span class="ml-auto flex flex-wrap gap-2">
                                @switch($qState)
                                    @case('on')
                                        <button type="button" wire:click="enforceQuota(false)" class="{{ $qButton }}">{{ __('Warn only') }}</button>
                                        @break
                                    @case('warn_only')
                                        <button type="button" wire:click="enforceQuota(true)" class="{{ $qButton }}">{{ __('Apply') }}</button>
                                        @break
                                    @case('off')
                                        <button type="button" wire:click="openQuota" class="flex h-8 items-center gap-1.5 rounded-md bg-accent px-3 text-[13px] font-medium text-accent-fg hover:brightness-110">{{ __('Turn on disk quotas') }}</button>
                                        @break
                                    @case('broken')
                                        <button type="button" wire:click="enableQuota" class="{{ $qButton }}">{{ __('Turn on again now') }}</button>
                                        @break
                                    @case('unsupported')
                                        @if (($qs['reason'] ?? '') !== 'fstype')
                                            <button type="button" wire:click="openQuota" class="{{ $qButton }}">{{ __('Try again') }}</button>
                                        @endif
                                        @break
                                    @case('unknown')
                                        <button type="button" wire:click="checkQuota" class="{{ $qButton }}">{{ __('Check') }}</button>
                                        @break
                                @endswitch
                            </span>
                        </div>
                        <p class="mt-1.5 text-2xs text-muted">
                            @switch($qState)
                                @case('enabling')
                                    {{ __('Installing the quota tools and counting every file on the disk. This can take a few minutes on large disks; you can leave this page.') }}
                                    @break
                                @case('on')
                                    {{ __('Customers cannot use more disk space than their plan allows: once it is full, the file manager, FTP and sites cannot write files and incoming mail is held back. Sites without a customer have no limit.') }}
                                    @break
                                @case('warn_only')
                                    {{ __('Quotas are on for the file system but limits are not enforced: a full disk only warns and blocks new sites and mailboxes; writing is not stopped.') }}
                                    @break
                                @case('broken')
                                    {{ __('Quotas were on but are off now (for example, the server started with a new kernel that lacks the quota module). Cpx tries to turn them on again every 5 minutes; until then the limits are only warnings.') }}
                                    @break
                                @case('unsupported')
                                    {{ match ($qs['reason'] ?? '') {
                                        'fstype' => __('The :fstype file system has no user quotas; the disk limit stays a warning.', ['fstype' => $qs['fstype'] ?? '?']),
                                        'xfs_mount' => __('XFS quotas can only be turned on when the disk is mounted: add the uquota option to /etc/fstab (rootflags=uquota on the kernel command line for the root disk) and restart the server. Until then the disk limit is only a warning.'),
                                        'no_fstab' => __('/etc/fstab has no line for :mount, so quota options would be lost at the next restart. The disk limit stays a warning.', ['mount' => $qs['mount'] ?? '/']),
                                        'kernel' => __('The running kernel has no quota module (quota_v2) and it could not be installed. Try again after the kernel is updated and the server restarted. Until then the disk limit is only a warning.'),
                                        default => $qs['detail'] ?? '',
                                    } }}
                                    @break
                                @case('off')
                                    {{ __('Quotas are not on for the file system, so the disk limit is only a warning. Once they are on, customers cannot use more disk space than their plan allows.') }}
                                    @break
                                @default
                                    {{ __('The server\'s disk quota support has not been checked yet.') }}
                            @endswitch
                        </p>
                        @if ($quota['error'] && ! $quota['enabling'])
                            <p class="mt-1.5 text-[13px] text-crit">{{ __('The last attempt failed: :error', ['error' => $quota['error']]) }}</p>
                        @endif
                    </div>
                </div>
                <div class="{{ $row }}">
                    <span>{{ __('IP addresses') }}</span>
                    <div class="font-mono text-[13px]">
                        @forelse ([...($server['addresses']['ipv4'] ?? []), ...($server['addresses']['ipv6'] ?? [])] as $ip)
                            <span class="block">{{ $ip }}</span>
                        @empty
                            <span class="font-sans text-muted">—</span>
                        @endforelse
                        <p class="mt-1 font-sans text-2xs text-muted"><x-t text="The address used in DNS records is chosen in :link."><x-slot:link><a href="{{ route('dns.settings') }}" wire:navigate class="text-accent hover:underline">{{ __('Server DNS settings') }}</a></x-slot:link></x-t></p>
                    </div>
                </div>
                <div class="{{ $row }}">
                    <span>{{ __('Operating system') }}</span>
                    <span>{{ $server['os'] ?? '—' }}<span class="block text-2xs text-muted">{{ __('Kernel :kernel', ['kernel' => $server['kernel'] ?? '—']) }}</span></span>
                </div>
                <div class="{{ $row }}">
                    <span>{{ __('Hardware') }}</span>
                    <span class="num">{{ __(':cpus · :memory_bytes memory', ['cpus' => isset($server['cpus']) ? __(':cpus core|:cpus cores', ['cpus' => $server['cpus']]) : '—', 'memory_bytes' => isset($server['memory_bytes']) ? \App\Support\Bytes::format((int) $server['memory_bytes']) : '—']) }}</span>
                </div>
                <div class="{{ $row }}">
                    <span>{{ __('Time zone') }}</span>
                    <span>{{ $server['timezone'] ?? '—' }} <a href="{{ route('settings.general') }}" wire:navigate class="ml-2 text-[13px] text-accent hover:underline">{{ __('Change') }}</a></span>
                </div>
                <div class="{{ $row }}">
                    <span>{{ __('Uptime') }}</span>
                    <span class="num">{{ $uptime(isset($server['uptime_seconds']) ? (int) $server['uptime_seconds'] : null) }}</span>
                </div>
            </div>
            <div class="mt-5">
                <button type="submit" wire:loading.attr="disabled" @disabled($agentError) class="h-9 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110 disabled:opacity-50">{{ __('Save') }}</button>
            </div>
        </form>
    </section>

    <x-modal :title="__('Turn on disk quotas')" show="confirmingQuota" size="max-w-xl">
        <div class="p-5 text-[13.5px]">
            <p class="font-semibold">{{ __('Turn on disk quotas?') }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('From then on, customers cannot use more disk space than their plan allows. Cpx will:') }}</p>
            <ul class="mt-3 list-disc space-y-1.5 pl-5 text-[13px]">
                <li>{{ __('Installs the quota package and, if the kernel lacks the quota module, the kernel\'s extra modules (linux-modules-extra).') }}</li>
                <li><x-t text="Adds quota options to the disk's line in :fstab; the previous version is kept as :backup."><x-slot:fstab><span class="font-mono text-[12.5px]">/etc/fstab</span></x-slot:fstab><x-slot:backup><span class="font-mono text-[12.5px]">/etc/fstab.before-cpx-quota</span></x-slot:backup></x-t></li>
                <li>{{ __('Remounts the disk without a restart and counts every file; this can take a few minutes on large disks.') }}</li>
            </ul>
            <p class="mt-3 text-[13px] text-muted">{{ __('If a step fails, the earlier steps are undone and the disk limit stays a warning. Sites keep running meanwhile.') }}</p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('confirmingQuota', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="enableQuota" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Open') }}</button>
            </div>
        </div>
    </x-modal>
</x-settings-page>
