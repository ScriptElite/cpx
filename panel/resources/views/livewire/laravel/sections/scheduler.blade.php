@php
    use App\Support\Badge;
    use App\Support\When;
    use Illuminate\Support\Carbon;
@endphp
<div>
    @if ($syncing)
        <div wire:poll.2s hidden></div>
    @endif
    @if ($agentError)
        <p class="border-b border-line bg-crit-soft/40 px-5 py-2.5 text-[13px] text-crit">{{ $agentError }}</p>
    @endif
    <div class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3 text-[13.5px]">
        <label class="flex items-center gap-2.5 font-medium">
            <input type="checkbox" @checked($app->scheduler) wire:click="toggle" @disabled($syncing) class="size-4 accent-[rgb(var(--accent))]">{{ __('Scheduler') }}
        </label>
        @if ($syncing)
            <x-status-badge :status="new Badge(__('Applying'), 'info', true)" />
        @elseif ($late)
            <x-status-badge :status="new Badge($lastRun ? __('Last run :last_run', ['last_run' => When::withTime($lastRun)]) : __('Has not run yet'), 'warn')" />
        @elseif ($enabled)
            <x-status-badge :status="new Badge(__('Running'), 'ok')" />
        @else
            <x-status-badge :status="new Badge(__('Off'), 'muted')" />
        @endif
        <span class="text-[13px] text-muted">@if ($lastRun)<x-t text="Last :part: :last_run" :with="['last_run' => When::withTime($lastRun)]"><x-slot:part><span class="font-mono">schedule:run</span></x-slot:part></x-t>@endif</span>
    </div>
    @if ($late && ! $syncing)
        <p class="border-b border-line bg-warn-soft/40 px-5 py-2.5 text-[13px]"><x-t text="The scheduler is on but has not run in the last :late_minutes minutes; tasks may be missed. See the :domain file for the error." :with="['late_minutes' => \App\Livewire\Laravel\Sections\Scheduler::LATE_MINUTES]"><x-slot:domain><span class="font-mono">/var/log/cpx/laravel/{{ $app->site->domain }}/schedule.log</span></x-slot:domain></x-t></p>
    @endif

    <div class="relative overflow-x-auto">
        <table class="w-full min-w-[760px] text-[13.5px]">
            <thead>
                <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                    <th class="w-10 py-2.5 pr-0 pl-5 font-medium"><span class="sr-only">{{ __('On') }}</span></th>
                    <th class="py-2.5 pr-3 pl-3 font-medium">{{ __('Command') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Schedule') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Next') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Last run') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Status') }}</th>
                    <th class="px-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @forelse ($tasks as $i => $t)
                    <tr wire:key="task-{{ $t['key'] ?? $i }}" class="hover:bg-surface-2/60">
                        <td class="py-3 pr-0 pl-5">
                            <input type="checkbox" @checked(! $t['off']) @if (isset($t['key'])) wire:click="toggleTask(@js($t['key']))" @else disabled @endif @disabled($syncing)
                                   aria-label="{{ __(':command on', ['command' => $t['command']]) }}" class="size-4 align-middle accent-[rgb(var(--accent))]">
                        </td>
                        <td class="py-3 pr-3 pl-3 {{ $t['off'] ? 'text-muted' : '' }}"><span class="font-mono text-[13px]">{{ $t['command'] }}</span>@if ($t['description'])<div class="text-2xs text-muted">{{ $t['description'] }}</div>@endif</td>
                        <td class="px-3 py-3 font-mono text-[13px] whitespace-nowrap {{ $t['off'] ? 'text-muted' : '' }}">{{ $t['expression'] }}</td>
                        <td class="px-3 py-3 whitespace-nowrap text-muted">{{ $t['off'] ? '—' : When::withTime(Carbon::parse($t['next'])) }}</td>
                        <td class="px-3 py-3 whitespace-nowrap text-muted">@if ($t['run']){{ When::withTime(Carbon::parse($t['run']['at'], config('cpx.timezone'))) }}@if ($t['run']['duration']) · {{ $t['run']['duration'] }}@endif @else—@endif</td>
                        <td class="px-3 py-3">
                            @if ($t['off'])
                                <x-status-badge :status="new Badge(__('Off'), 'muted')" />
                            @elseif ($t['run'])
                                <x-status-badge :status="$t['run']['ok'] ? new Badge(__('Succeeded'), 'ok') : new Badge(__('Failed'), 'crit')" />
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="px-3 py-3 text-right whitespace-nowrap">
                            @if ($t['artisan'])
                                <button type="button" wire:click="runNow(@js($t['command']))" class="text-[13px] text-muted hover:text-fg">{{ __('Run now') }}</button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-5 py-10 text-center text-muted"><x-t text="The application has no scheduled tasks. Tasks are defined in :part."><x-slot:part><span class="font-mono">routes/console.php</span></x-slot:part></x-t></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="border-t border-line px-5 py-3 text-2xs text-muted"><x-t text="Tasks are read from the application itself. Cpx runs the :part command every minute with a systemd timer, as the site's user; its output is written to the :part2 file. A task you turn off is skipped when it is due and your code stays as it is; Run now still runs it by hand."><x-slot:part><span class="font-mono">schedule:run</span></x-slot:part><x-slot:part2><span class="font-mono">schedule.log</span></x-slot:part2></x-t></p>
</div>
