@php
    use App\Models\CronJob;
    use App\Services\Sites\CronJobs;
    use App\Support\Badge;
    use App\Support\When;
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2';
    $badge = fn (?string $status) => $status ? new Badge(CronJobs::STATUSES[$status][0] ?? $status, CronJobs::STATUSES[$status][1] ?? 'muted') : null;
@endphp
<div class="space-y-6">
    <div>
        <x-site-header :site="$site" active="overview" :tool="__('Scheduled tasks')" />
        <h1 class="mt-6 text-[18px] font-semibold tracking-tight">{{ __('Scheduled tasks') }}</h1>
        <p class="mt-1 text-[13px] text-muted">
            <x-t text="Commands run at the times you set in the site's folder, as the :name user, with the site's PHP :php_version. A task does not start again before its previous run finishes. Times follow the server's time zone (:config)." :with="['php_version' => $site->php_version, 'config' => config('cpx.timezone')]"><x-slot:name><span class="font-mono text-fg">{{ $site->systemUser->name }}</span></x-slot:name></x-t>
            @if ($site->laravelApp)
                <x-t text="You do not need to add a task for Laravel's scheduler: :link."><x-slot:link><a href="{{ route('laravel.show', ['app' => $site->laravelApp->id, 'section' => 'scheduler']) }}" wire:navigate class="text-accent hover:underline">{{ __('Laravel → Scheduler') }}</a></x-slot:link></x-t>
            @endif
        </p>
    </div>

    @if ($site->isSuspended())
        <p class="flex items-start gap-2 rounded-lg bg-warn-soft p-3 text-[13px]"><x-icon name="pause" class="mt-0.5 shrink-0 text-warn" />{{ __('The tasks are not running because the account is suspended; they continue where they left off when the account is active again.') }}</p>
    @endif

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            <button type="button" wire:click="openCreate" @disabled($refusal) title="{{ $refusal }}" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">
                <x-icon name="plus" />{{ __('Add task') }}
            </button>
            @if ($refusal)
                <span class="text-[13px] text-muted">{{ $refusal }}</span>
            @endif
        </div>
        <div class="relative overflow-x-auto">
            <table class="w-full text-[13.5px] sm:min-w-[720px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="hidden px-3 py-2.5 pl-5 font-medium sm:table-cell">{{ __('Type') }}</th>
                        <th class="py-2.5 pr-3 pl-3 font-medium sm:pl-3">{{ __('Command') }}</th>
                        <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Time') }}</th>
                        <th class="hidden px-3 py-2.5 font-medium md:table-cell">{{ __('Last run') }}</th>
                        <th class="py-2.5 pr-5 pl-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @forelse ($tasks as $task)
                        <tr wire:key="cron-{{ $task->id }}" @class(['hover:bg-surface-2/60', 'text-muted' => ! $task->enabled])>
                            <td class="hidden px-3 py-3 pl-5 whitespace-nowrap sm:table-cell">
                                <span class="inline-flex rounded bg-surface-2 px-1.5 py-0.5 text-2xs font-medium text-muted">{{ __(CronJob::TYPES[$task->type] ?? 'Shell script') }}</span>
                            </td>
                            <td class="max-w-0 py-3 pr-3 pl-3 sm:w-[40%]">
                                <span class="block font-mono text-[13px] break-all sm:truncate sm:break-normal" title="{{ $task->command }}">{{ $task->command }}</span>
                                @if ($task->note)
                                    <span class="mt-0.5 block text-[12.5px] text-muted">{{ $task->note }}</span>
                                @endif
                                <span @class(['mt-0.5 block text-[12.5px] text-muted sm:hidden', 'font-mono' => ! $task->scheduleIsHuman()])>{{ $task->scheduleLabel() }}</span>
                            </td>
                            <td class="hidden px-3 py-3 sm:table-cell">
                                @if ($task->enabled)
                                    <span @class(['font-mono text-[13px]' => ! $task->scheduleIsHuman()])>{{ $task->scheduleLabel() }}</span>
                                    @if (! $task->scheduleIsHuman())
                                        <span class="block text-2xs text-muted">{{ __('next: :task', ['task' => When::withTime($task->nextRun())]) }}</span>
                                    @endif
                                @else
                                    <x-status-badge :status="new Badge(__('Paused'), 'muted')" />
                                @endif
                            </td>
                            <td class="hidden px-3 py-3 whitespace-nowrap md:table-cell">
                                @if ($task->last_run_at)
                                    <x-status-badge :status="$badge($task->last_status)" />
                                    <span class="num ml-1 text-[12.5px] text-muted">{{ When::withTime($task->last_run_at) }}</span>
                                @else
                                    <span class="text-muted">{{ __('Has not run yet') }}</span>
                                @endif
                            </td>
                            <td class="py-3 pr-5 pl-3 text-right align-top whitespace-nowrap sm:align-middle">
                                <div class="flex flex-col items-end gap-1.5 sm:block">
                                <button type="button" wire:click="runNow({{ $task->id }})" class="text-[13px] text-accent hover:underline">{{ __('Run now') }}</button>
                                <button type="button" wire:click="openHistory({{ $task->id }})" class="text-[13px] text-accent hover:underline sm:ml-3">{{ __('History') }}</button>
                                @if ($task->enabled)
                                    <button type="button" wire:click="pause({{ $task->id }})" class="text-[13px] text-accent hover:underline sm:ml-3">{{ __('Pause') }}</button>
                                @else
                                    <button type="button" wire:click="resume({{ $task->id }})" class="text-[13px] text-accent hover:underline sm:ml-3">{{ __('Resume') }}</button>
                                @endif
                                <button type="button" wire:click="openEdit({{ $task->id }})" class="text-[13px] text-accent hover:underline sm:ml-3">{{ __('Edit') }}</button>
                                <button type="button" wire:click="confirmDelete({{ $task->id }})" class="text-[13px] text-crit hover:underline sm:ml-3">{{ __('Delete') }}</button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-5 py-12 text-center">
                                <p class="font-medium">{{ __('No scheduled tasks yet') }}</p>
                                <p class="mt-1 text-[13px] text-muted">{{ __('Add a task to run a script every night, every hour or every few minutes.') }}</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="num border-t border-line px-5 py-3 text-2xs text-muted">
            {{ __(':text · The last 64 KB of output of each run is kept; the last 20 runs per task.', ['text' => $usage ? __(':text scheduled tasks (plan)', ['text' => $usage['text']]) : __(':count task|:count tasks', ['count' => $tasks->count()])]) }}
        </p>
    </section>

    {{-- 添加任务 / 编辑 --}}
    <x-modal title="{{ $editId ? __('Edit task') : __('Add task') }}" show="editing" size="max-w-2xl">
        <form wire:submit="save">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $editId ? __('Edit task') : __('Add task') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                {{-- 任务类型 --}}
                <div class="grid items-start gap-x-4 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]">
                    <label for="cron-type" class="sm:pt-2">{{ __('Task type') }}</label>
                    <div>
                        <select id="cron-type" wire:model.live="type" class="{{ $field }} border-line">
                            @foreach (CronJob::TYPES as $value => $label)
                                <option value="{{ $value }}">{{ __($label) }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                {{-- 执行周期（引导式，演示版） --}}
                @php
                    $weekdays = [0 => __('Sunday'), 1 => __('Monday'), 2 => __('Tuesday'), 3 => __('Wednesday'), 4 => __('Thursday'), 5 => __('Friday'), 6 => __('Saturday')];
                    $num = 'h-9 w-14 rounded-md border bg-surface px-2 text-center text-[13px] outline-none focus:border-accent';
                @endphp
                <div class="grid items-start gap-x-4 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]">
                    <label class="sm:pt-2">{{ __('Execution cycle') }}</label>
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <select wire:model.live="cronMode" class="{{ $field }} border-line sm:w-36">
                                <option value="daily">{{ __('Every day') }}</option>
                                <option value="ndays">{{ __('Every N days') }}</option>
                                <option value="hourly">{{ __('Every hour') }}</option>
                                <option value="nhours">{{ __('Every N hours') }}</option>
                                <option value="nminutes">{{ __('Every N minutes') }}</option>
                                <option value="weekly">{{ __('Every week') }}</option>
                                <option value="monthly">{{ __('Every month') }}</option>
                                <option value="nseconds" disabled>{{ __('Every N seconds') }}</option>
                                <option value="custom_expr">{{ __('Custom') }}</option>
                            </select>

                            @if (in_array($cronMode, ['daily', 'ndays', 'weekly', 'monthly'], true))
                                @if ($cronMode === 'weekly')
                                    <select wire:model.live="cronWeekday" class="{{ $field }} border-line sm:w-28">
                                        @foreach ($weekdays as $v => $label)
                                            <option value="{{ $v }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                @elseif ($cronMode === 'monthly')
                                    <input type="number" min="1" max="31" wire:model.live="cronMonthday" class="{{ $num }} border-line">
                                    <span class="text-[13px] text-muted">{{ __('day of month') }}</span>
                                @elseif ($cronMode === 'ndays')
                                    <input type="number" min="1" max="31" wire:model.live="cronN" class="{{ $num }} border-line">
                                    <span class="text-[13px] text-muted">{{ __('days') }}</span>
                                @endif
                                <input type="number" min="0" max="23" wire:model.live="cronHour" class="{{ $num }} border-line">
                                <span class="text-[13px] text-muted">{{ __('hour') }}</span>
                                <input type="number" min="0" max="59" wire:model.live="cronMinute" class="{{ $num }} border-line">
                                <span class="text-[13px] text-muted">{{ __('minute') }}</span>
                            @elseif ($cronMode === 'hourly')
                                <input type="number" min="0" max="59" wire:model.live="cronMinute" class="{{ $num }} border-line">
                                <span class="text-[13px] text-muted">{{ __('minute') }}</span>
                            @elseif ($cronMode === 'nhours')
                                <input type="number" min="1" max="23" wire:model.live="cronN" class="{{ $num }} border-line">
                                <span class="text-[13px] text-muted">{{ __('hours') }}</span>
                                <input type="number" min="0" max="59" wire:model.live="cronMinute" class="{{ $num }} border-line">
                                <span class="text-[13px] text-muted">{{ __('minute') }}</span>
                            @elseif ($cronMode === 'nminutes')
                                <input type="number" min="1" max="59" wire:model.live="cronN" class="{{ $num }} border-line">
                                <span class="text-[13px] text-muted">{{ __('minutes') }}</span>
                            @endif
                        </div>

                        @if ($cronMode === 'custom_expr')
                            <input id="cron-schedule" wire:model="schedule" aria-label="{{ __('Custom') }}" spellcheck="false" autocomplete="off" placeholder="30 2 * * *" class="{{ $field }} mt-2 font-mono {{ $errors->has('schedule') ? 'border-crit' : 'border-line' }}">
                        @endif

                        @error('schedule')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">
                                @if ($cronMode === 'custom_expr')
                                    <x-t text="minute · hour · day of month · month · day of week. Example: :part every weekday at 02:30."><x-slot:part><span class="font-mono">30 2 * * 1-5</span></x-slot:part></x-t>
                                @else
                                    {{ $this->cronHint() }}
                                @endif
                            </p>
                        @enderror
                    </div>
                </div>

                {{-- 命令 / 地址 --}}
                <div class="grid items-start gap-x-4 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]">
                    <label for="cron-command" class="sm:pt-2">{{ $type === 'shell' ? __('Command') : __('URL') }}</label>
                    <div>
                        @if ($type === 'shell')
                            <input id="cron-command" wire:model="command" required spellcheck="false" autocomplete="off" placeholder="{{ __('php public_html/cron.php') }}" class="{{ $field }} font-mono {{ $errors->has('command') ? 'border-crit' : 'border-line' }}">
                        @else
                            <input id="cron-command" wire:model="command" required type="url" spellcheck="false" autocomplete="off" placeholder="https://example.com/cron" class="{{ $field }} font-mono {{ $errors->has('command') ? 'border-crit' : 'border-line' }}">
                        @endif
                        @error('command')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @elseif ($type === 'shell')
                            <p class="mt-1.5 text-2xs text-muted"><x-t text="Runs in the site folder; :part is the site's PHP version."><x-slot:part><span class="font-mono">php</span></x-slot:part></x-t></p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ $type === 'url_post' ? __('Sends an empty POST request to this address.') : __('Requests this address with GET.') }}</p>
                        @enderror
                    </div>
                </div>

                {{-- 时间限制 + 备注 — 合并成一行小项 --}}
                <div class="grid items-start gap-x-4 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]">
                    <span class="sm:pt-2"></span>
                    <div class="flex flex-wrap items-start gap-x-6 gap-y-3">
                        <div class="min-w-0">
                            <label for="cron-timeout" class="block text-2xs text-muted">{{ __('Time limit') }}</label>
                            <select id="cron-timeout" wire:model="timeout" class="{{ $field }} mt-1 border-line sm:w-40">
                                @foreach (CronJobs::TIMEOUTS as $seconds => $label)
                                    <option value="{{ $seconds }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="min-w-0 flex-1">
                            <label for="cron-note" class="block text-2xs text-muted">{{ __('Notice') }}</label>
                            <input id="cron-note" wire:model="note" maxlength="100" placeholder="{{ __('optional, for example Nightly report') }}" class="{{ $field }} mt-1 {{ $errors->has('note') ? 'border-crit' : 'border-line' }}">
                        </div>
                    </div>
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('editing', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-50">
                    <span wire:loading.remove wire:target="save">{{ $editId ? __('Save') : __('Add the task') }}</span>
                    <span wire:loading wire:target="save">{{ __('Applying…') }}</span>
                </button>
            </div>
        </form>
    </x-modal>

    {{-- 删除确认 --}}
    @php $deleting = $deletingId ? $tasks->firstWhere('id', $deletingId) : null; @endphp
    <div x-data x-show="$wire.deletingId !== null" x-cloak class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.deletingId = null">
        <div class="w-full max-w-md rounded-xl border border-line bg-surface p-5 text-[13.5px] shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Delete task') }}">
            <p class="font-semibold">{{ __('Delete the task?') }}</p>
            <p class="mt-1 truncate font-mono text-[12.5px]">{{ $deleting?->command }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('It will not run again and its history is deleted. You can undo it within 10 minutes.') }}</p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('deletingId', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="delete" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Delete task') }}</button>
            </div>
        </div>
    </div>

    {{-- 历史 --}}
    @if ($history !== null)
        @php
            $historyTask = $tasks->firstWhere('id', $historyId);
            $run = collect($history['runs'])->firstWhere('id', $runId);
        @endphp
        <div x-data class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.closeHistory()">
            <div class="flex max-h-[85vh] w-full max-w-4xl flex-col rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Run history') }}">
                <div class="flex h-12 shrink-0 items-center gap-3 border-b border-line px-5">
                    <h2 class="text-[14.5px] font-semibold">{{ __('Run history') }}</h2>
                    <span class="min-w-0 flex-1 truncate font-mono text-[12.5px] text-muted">{{ $historyTask?->command }}</span>
                    <button type="button" wire:click="openHistory({{ $historyId }})" class="rounded-md p-1.5 text-muted hover:bg-surface-2 hover:text-fg" aria-label="{{ __('Refresh') }}" title="{{ __('Refresh') }}"><x-icon name="refresh-cw" class="size-3.5" /></button>
                </div>
                @if ($history['error'])
                    <p class="p-5 text-[13px] text-crit">{{ $history['error'] }}</p>
                @elseif ($history['runs'] === [])
                    <p class="p-5 text-[13px] text-muted">{{ $history['running'] ? __('The task is running now; its output appears here when it finishes.') : __('The task has not run yet.') }}</p>
                @else
                    <div class="grid min-h-0 flex-1 sm:grid-cols-[240px_1fr]">
                        <ul class="max-h-40 divide-y divide-line overflow-y-auto border-b border-line sm:max-h-none sm:border-r sm:border-b-0">
                            @if ($history['running'])
                                <li class="flex items-center gap-2 px-4 py-2.5 text-[13px] text-info"><x-icon name="loader-circle" class="size-3.5 animate-spin" />{{ __('Running now') }}</li>
                            @endif
                            @foreach ($history['runs'] as $r)
                                <li>
                                    <button type="button" wire:click="showRun('{{ $r['id'] }}')" @class(['flex w-full items-center gap-2 px-4 py-2.5 text-left text-[13px] hover:bg-surface-2', 'bg-surface-2' => $r['id'] === $runId])>
                                        <x-status-badge :status="$badge($r['status'])" />
                                        <span class="num ml-auto text-[12.5px] text-muted">{{ When::withTime(\Illuminate\Support\Carbon::parse($r['started_at'])) }}</span>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                        <div class="flex min-h-0 min-w-0 flex-col">
                            @if ($run)
                                <p class="num flex flex-wrap gap-x-4 gap-y-1 border-b border-line px-4 py-2.5 text-[12.5px] text-muted">
                                    <span>{{ ($run['trigger'] ?? '') === 'manual' ? __('Started by hand') : __('Ran on schedule') }}</span>
                                    @unless ($run['skipped'] ?? false)
                                        <span>{{ __('Took :duration_ms s', ['duration_ms' => \App\Support\Num::format(($run['duration_ms'] ?? 0) / 1000, 1)]) }}</span>
                                        <span>{{ __('Exit code') }} <span class="font-mono">{{ $run['exit_code'] }}</span></span>
                                    @endunless
                                    @if ($run['truncated'] ?? false)
                                        <span>{{ __('The last 64 KB of output') }}</span>
                                    @endif
                                </p>
                                <pre class="min-h-48 flex-1 overflow-auto bg-surface-2 p-4 font-mono text-[12px] leading-relaxed whitespace-pre-wrap">{{ ($run['skipped'] ?? false) ? __('This run was skipped because the previous run had not finished yet.') : (($run['output'] ?? '') !== '' ? $run['output'] : __('(no output)')) }}</pre>
                            @endif
                        </div>
                    </div>
                @endif
                <div class="flex shrink-0 justify-end border-t border-line px-5 py-3">
                    <button type="button" wire:click="closeHistory" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
                </div>
            </div>
        </div>
    @endif
</div>
