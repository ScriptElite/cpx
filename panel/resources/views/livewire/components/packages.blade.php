{{-- Ubuntu 更新：Ubuntu 自带的可更新软件包、它们要求的重启以及自动安全更新。需要 $system 和 $busy。 --}}
@php
    use App\Support\Badge;
    use App\Support\When;
    use Illuminate\Support\Carbon;
    $kind = fn (array $r) => match (true) {
        $r['held'] => new Badge(__('Held'), 'muted'),
        $r['phased'] => new Badge(__('Phased'), 'muted'),
        $r['new'] => new Badge(__('New package'), 'info'),
        $r['security'] => new Badge(__('Security'), 'warn'),
        default => new Badge(__('Regular'), 'muted'),
    };
    $can = $system['can'] ?? false;
    $disabled = $busy || ! $can;
    $link = 'text-[13px] text-accent hover:underline disabled:opacity-40 disabled:no-underline';
@endphp
@if ($system === null || $system['error'])
    <p class="px-5 py-8 text-center text-[13.5px] text-muted">{{ $system['error'] ?? '' }}</p>
@else
    @php($reboot = $system['reboot'])
    @if (($reboot['required'] ?? false) || ($reboot['scheduled'] ?? null))
        <div class="flex flex-col gap-3 border-b border-line bg-warn-soft px-5 py-3.5 text-[13.5px] sm:flex-row sm:items-center" role="status">
            <x-icon name="power" class="hidden shrink-0 text-warn sm:block" />
            <div class="min-w-0 flex-1">
                @if ($reboot['scheduled'] ?? null)
                    <p class="font-medium">{{ __('The server will restart at about :time', ['time' => When::time(Carbon::parse($reboot['scheduled']))]) }}</p>
                    <p class="mt-0.5 text-[13px] text-muted">{{ __('Sites, mail and the panel will be unreachable for a few minutes.') }}</p>
                @else
                    <p class="font-medium">{{ __('The server needs a restart') }}</p>
                    <p class="mt-0.5 text-[13px] break-words text-muted">
                        {{ __('The new versions take effect only after a restart: :packages.', ['packages' => implode(', ', array_slice($reboot['packages'] ?? [], 0, 4)) ?: __('kernel')]) }}
                        @if ($reboot['since'] ?? null)
                            <span title="{{ When::dateTime(Carbon::parse($reboot['since'])) }}">{{ __('First asked for :since.', ['since' => Carbon::parse($reboot['since'])->diffForHumans()]) }}</span>
                        @endif
                    </p>
                @endif
            </div>
            @if ($reboot['scheduled'] ?? null)
                <button type="button" wire:click="abortReboot" @disabled(! $can) class="h-9 shrink-0 self-start rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40 sm:self-auto">{{ __('Cancel the restart') }}</button>
            @else
                <button type="button" wire:click="askReboot" @disabled($disabled) class="h-9 shrink-0 self-start rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40 sm:self-auto">{{ __('Restart') }}</button>
            @endif
        </div>
    @endif

    <div class="flex flex-wrap items-center gap-3 px-5 py-3">
        <div class="flex gap-1 rounded-md bg-surface-2 p-0.5 text-[13px]" role="group" aria-label="{{ __('Show') }}">
            @foreach (['all' => __('All (:count)', ['count' => $system['counts']['all']]), 'security' => __('Security (:count)', ['count' => $system['counts']['security']])] as $key => $label)
                <button type="button" wire:click="$set('packageFilter', '{!! $key !!}')" aria-pressed="{{ $packageFilter === $key ? 'true' : 'false' }}"
                        @class(['h-7 rounded px-2.5', 'bg-surface font-medium shadow-sm' => $packageFilter === $key, 'text-muted hover:text-fg' => $packageFilter !== $key])>{{ $label }}</button>
            @endforeach
        </div>
        <div class="ml-auto flex flex-wrap items-center gap-2">
            @if ($selected !== [])
                <button type="button" wire:click="askPackages('selected')" @disabled($disabled) class="h-9 rounded-md border border-line px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40">{{ trans_choice('Update selected (:count)', count($selected)) }}</button>
            @endif
            <button type="button" wire:click="askPackages('all')" @disabled($disabled || $system['counts']['upgradable'] === 0) class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">
                <x-icon name="download" />{{ __('Update all (:count)', ['count' => $system['counts']['upgradable']]) }}
            </button>
        </div>
    </div>

    @if ($system['rows'] === [])
        <div class="flex flex-col items-center gap-2 border-t border-line px-5 py-10 text-center text-[13.5px]">
            <span class="grid size-10 place-items-center rounded-full bg-ok-soft text-ok"><x-icon name="circle-check" class="size-5" /></span>
            <p class="font-medium">{{ $packageFilter === 'security' ? __('No security updates waiting') : __('All packages are up to date') }}</p>
            <p class="text-[13px] text-muted">{{ __('Press "Check for updates" to look for new ones; Cpx also checks every night.') }}</p>
        </div>
    @else
        <div class="relative overflow-x-auto border-t border-line">
            <table class="w-full text-[13.5px] sm:min-w-[720px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="w-10 py-2.5 pl-5">
                            @php($selectable = array_filter($system['rows'], fn ($r) => $r['selectable']))
                            <input type="checkbox" aria-label="{{ __('Select all') }}" class="size-4 accent-accent" @disabled($disabled || $selectable === [])
                                   @checked($selectable !== [] && count($selected) >= count($selectable))
                                   wire:click="selectAllPackages($event.target.checked)">
                        </th>
                        <th class="py-2.5 pr-3 pl-2 font-medium">{{ __('System package') }}</th>
                        <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Version') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Type') }}</th>
                        <th class="hidden px-3 py-2.5 font-medium md:table-cell">{{ __('Source') }}</th>
                        <th class="hidden py-2.5 pr-5 pl-3 sm:table-cell"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($system['rows'] as $r)
                        <tr wire:key="pkg-{{ $r['name'] }}" class="hover:bg-surface-2/60">
                            <td class="py-3 pl-5 align-top">
                                @if ($r['selectable'])
                                    <input type="checkbox" wire:model.live="selected" value="{{ $r['name'] }}" aria-label="{{ __('Select :name', ['name' => $r['name']]) }}" class="mt-0.5 size-4 accent-accent" @disabled($disabled)>
                                @endif
                            </td>
                            <td class="py-3 pr-3 pl-2">
                                <span class="font-mono text-[13px] font-medium break-all">{{ $r['name'] }}</span>
                                @if ($r['component_name'])
                                    <span class="ml-1.5 rounded bg-surface-2 px-1.5 py-0.5 text-2xs whitespace-nowrap text-muted" title="{{ __('Cpx checks this component after the update') }}">{{ $r['component_name'] }}</span>
                                @endif
                                <span class="mt-0.5 block text-2xs text-muted">
                                    @if ($r['held'])
                                        {{ __('Held with apt-mark hold; Cpx does not update it.') }}
                                    @elseif ($r['phased'])
                                        {{ __('The distribution is rolling this update out to servers in phases; it can be chosen once this server\'s turn comes.') }}
                                    @elseif ($r['new'])
                                        {{ __('Comes with an update.') }}
                                    @elseif ($r['kept_back'])
                                        {{ __('"Update all" skips this one; it can be updated on its own.') }}
                                    @endif
                                </span>
                                <span class="mt-0.5 block font-mono text-2xs text-muted sm:hidden">{{ $r['installed'] ? $r['installed'].' → ' : '' }}{{ $r['version'] }}</span>
                            </td>
                            <td class="hidden px-3 py-3 font-mono text-[12.5px] whitespace-nowrap sm:table-cell">
                                @if ($r['installed'])
                                    <span class="text-muted">{{ $r['installed'] }}</span> <span class="text-muted">→</span>
                                @endif
                                {{ $r['version'] }}
                            </td>
                            <td class="px-3 py-3"><x-status-badge :status="$kind($r)" /></td>
                            <td class="hidden px-3 py-3 text-[13px] text-muted md:table-cell">{{ $r['source'] ?? '—' }}</td>
                            <td class="hidden py-3 pr-5 pl-3 text-right sm:table-cell">
                                @if ($r['selectable'])
                                    <button type="button" wire:click="askPackages('one', @js($r['name']))" @disabled($disabled) class="{{ $link }}">{{ __('Update') }}</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @php($auto = $system['auto'])
    @if ($auto !== null)
        <div class="grid grid-cols-1 gap-x-6 gap-y-2 border-t border-line px-5 py-4 text-[13.5px] md:grid-cols-[220px_1fr]">
            <p class="font-medium md:pt-2">{{ __('Automatic security updates') }}</p>
            <div class="flex flex-wrap items-center gap-3">
                <x-status-badge :status="$auto['enabled'] ? new Badge(__('On'), 'ok') : new Badge(__('Off'), 'warn')" />
                <span class="min-w-0 flex-1 text-[13px] text-muted">
                    @if ($auto['enabled'])
                        {{ ($auto['security_only'] ?? true) ? __('The system installs security updates by itself every day (unattended-upgrades).') : __('The system installs updates by itself every day; its settings also allow archives other than security.') }}
                        @if ($auto['last_run'] ?? null)
                            <span title="{{ When::dateTime(Carbon::parse($auto['last_run'])) }}">{{ __('Last run :when.', ['when' => Carbon::parse($auto['last_run'])->diffForHumans()]) }}</span>
                        @endif
                        {{ ($auto['reboot'] ?? false) ? __('It restarts the server itself when needed.') : __('It never restarts the server itself.') }}
                    @else
                        {{ ($auto['installed'] ?? false) ? __('Security updates arrive only when you install them here.') : __('unattended-upgrades is not installed; turning this on installs it.') }}
                    @endif
                </span>
                <button type="button" wire:click="setAutoUpdates({{ $auto['enabled'] ? 'false' : 'true' }})" wire:loading.attr="disabled" @disabled($disabled) class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2 disabled:opacity-40">{{ $auto['enabled'] ? __('Turn off') : __('Open') }}</button>
            </div>
        </div>
    @endif
    <p class="border-t border-line px-5 py-3 text-2xs text-muted">
        {{ __('Cpx never removes a package while updating and keeps configuration files changed on the server. When a package of a Cpx component (Nginx, PHP, a database server...) is updated, Cpx writes its settings again, restarts the service and checks it.') }}
        @unless ($can)
            {{ __('Only full administrators can start updates.') }}
        @endunless
    </p>
@endif
