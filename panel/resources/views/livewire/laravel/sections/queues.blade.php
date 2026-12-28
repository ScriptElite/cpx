@php
    use App\Support\Badge;
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2';
    $num = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent num';
    $fields = [
        'timeout' => [__('Timeout'), __('seconds; a job running longer is stopped')],
        'tries' => [__('Tries'), __('before a job counts as failed')],
        'backoff' => [__('Backoff'), __('seconds; before retrying')],
        'sleep' => [__('Idle sleep'), __('seconds; while the queue is empty')],
        'max_jobs' => [__('Max jobs'), __('then the process is renewed (0 unlimited)')],
        'max_time' => [__('Max time'), __('seconds; then the process is renewed (0 unlimited)')],
        'memory' => [__('Memory limit'), 'MB'],
    ];
@endphp
<div>
    @if ($syncing)
        <div wire:poll.2s hidden></div>
    @endif
    @if ($agentError)
        <p class="border-b border-line bg-crit-soft/40 px-5 py-2.5 text-[13px] text-crit">{{ $agentError }}</p>
    @endif
    @if ($app->processes_state === 'failed')
        <div class="flex flex-wrap items-center gap-3 border-b border-line bg-crit-soft/40 px-5 py-2.5 text-[13px]">
            <span class="text-crit">{{ __('The worker settings could not be applied on the server:') }} <span class="font-mono">{{ $app->processes_error }}</span></span>
            <button type="button" wire:click="retrySync" class="ml-auto text-accent hover:underline">{{ __('Try again') }}</button>
        </div>
    @endif

    @if ($horizon)
        <div class="flex flex-wrap items-center gap-3 border-b border-line bg-info-soft/40 px-5 py-2.5 text-[13px]">
            <span>{{ __('Horizon processes the queues; the workers below do not run until Horizon is turned off.') }}</span>
            <button type="button" wire:click="$dispatch('show-section', { section: 'processes' })" class="ml-auto text-accent hover:underline">{{ __('Processes') }}</button>
        </div>
    @endif

    @if ($operate)
    <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
        <button type="button" wire:click="openWorker" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110"><x-icon name="plus" />{{ __('Add worker') }}</button>
        <button type="button" wire:click="restart" @disabled($workers->sum('processes') === 0) class="{{ $btn }} disabled:opacity-40"><x-icon name="rotate-cw" />{{ __('Restart') }}</button>
        <button type="button" wire:click="openFailed" class="{{ $btn }}">{{ __('Failed jobs') }}
            @if ($failedCount)<span class="num rounded-full bg-crit-soft px-1.5 text-2xs font-medium text-crit">{{ $failedCount }}</span>@endif
        </button>
        @if ($syncing)
            <span class="ml-auto flex items-center gap-2 text-[13px] text-muted"><x-icon name="loader-circle" class="animate-spin" />{{ __('Applying on the server') }}</span>
        @endif
    </div>
    @endif

    <div class="relative overflow-x-auto">
        <table class="w-full min-w-[760px] text-[13.5px]">
            <thead>
                <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                    <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Worker') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Queue') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Process') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Waiting') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Timeout') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Status') }}</th>
                    <th class="px-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @forelse ($workers as $w)
                    @php
                        $active = collect($states[$w->name] ?? [])->where('state', 'active')->count();
                        $waiting = collect($w->queues())->sum(fn ($q) => (int) ($pending[(string) $w->connection.'|'.$q] ?? 0));
                        $problem = $problems[$w->id] ?? null;
                        $badge = match (true) {
                            $w->processes === 0 => new Badge(__('Stopped'), 'muted'),
                            $problem !== null && ! $horizon && ! $syncing => new Badge(__('No connection'), 'crit'),
                            $horizon => new Badge(__('Horizon is processing'), 'muted'),
                            $syncing => new Badge(__('Applying'), 'info', true),
                            $active >= $w->processes => new Badge(__('Running'), 'ok'),
                            $active > 0 => new Badge(__(':active / :processes running', ['active' => $active, 'processes' => $w->processes]), 'warn'),
                            default => new Badge(__('Not running'), 'crit'),
                        };
                    @endphp
                    <tr wire:key="w-{{ $w->id }}" class="hover:bg-surface-2/60">
                        <td class="py-3 pr-3 pl-5 font-mono text-[13px]">{!! e($w->name) !!}<div class="font-sans text-2xs {{ $problem ? 'text-crit' : 'text-muted' }}">{{ $w->connection ?: __('default connection') }}</div></td>
                        <td class="px-3 py-3 font-mono text-[13px]">{!! e(implode(', ', $w->queues())) !!}</td>
                        <td class="px-3 py-3">
                            <span class="inline-flex items-center rounded-md border border-line">
                                <button type="button" wire:click="scale({{ $w->id }}, -1)" @disabled($w->processes === 0) aria-label="{{ __('Decrease') }}" class="grid size-7 place-items-center text-muted hover:text-fg disabled:opacity-40"><x-icon name="minus" class="size-3.5" /></button>
                                <span class="num w-7 text-center">{{ $w->processes }}</span>
                                <button type="button" wire:click="scale({{ $w->id }}, 1)" @disabled($w->processes >= \App\Livewire\Laravel\Sections\Queues::MAX_PROCESSES) aria-label="{{ __('Increase') }}" class="grid size-7 place-items-center text-muted hover:text-fg disabled:opacity-40"><x-icon name="plus" class="size-3.5" /></button>
                            </span>
                        </td>
                        <td class="num px-3 py-3 {{ $waiting > 0 ? '' : 'text-muted' }}">{{ $pending === [] ? '—' : $waiting }}</td>
                        <td class="num px-3 py-3 whitespace-nowrap text-muted">{{ __(':timeout s', ['timeout' => $w->timeout]) }}</td>
                        <td class="px-3 py-3"><x-status-badge :status="$badge" /></td>
                        <td class="space-x-3 px-3 py-3 text-right whitespace-nowrap">
                            <button type="button" wire:click="openWorker({{ $w->id }})" class="text-[13px] text-muted hover:text-fg">{{ __('Settings') }}</button>
                            <button type="button" wire:click="deleteWorker({{ $w->id }})" class="text-[13px] text-muted hover:text-crit">{{ __('Delete') }}</button>
                        </td>
                    </tr>
                    @if ($problem !== null && $w->processes > 0 && ! $horizon)
                        <tr wire:key="wp-{{ $w->id }}" class="bg-crit-soft/40">
                            <td colspan="7" class="px-5 py-2.5 text-[13px]">
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                    <span class="text-crit">{{ __('The worker cannot start:') }} {{ $problem }}</span>
                                    @if ($operate && $w->connection && $defaultWorks)
                                        <button type="button" wire:click="useDefaultConnection({{ $w->id }})" class="ml-auto text-accent hover:underline">{{ __('Use the default connection') }}</button>
                                    @elseif ($operate)
                                        <button type="button" wire:click="openWorker({{ $w->id }})" class="ml-auto text-accent hover:underline">{{ __('Settings') }}</button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="7" class="px-5 py-10 text-center"><p class="font-medium">{{ __('No queue workers') }}</p><p class="mt-1 text-[13px] text-muted">{{ __('If the application pushes jobs to a queue, add a worker to run them.') }}</p></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="border-t border-line px-5 py-3 text-2xs text-muted"><x-t text="Each process runs continuously as a separate systemd service, restarts if it crashes, and writes its log to the :domain file. Workers restart after every deployment and every .env save. The application needs no extra Composer package."><x-slot:domain><span class="font-mono">/var/log/cpx/laravel/{{ $app->site->domain }}/queue.log</span></x-slot:domain></x-t></p>

    {{-- 工作进程设置 --}}
    <x-modal :title="__('Worker settings')" show="editing">
        <form wire:submit="saveWorker">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $workerId ? __('Worker settings') : __('Add worker') }}</h2>
            <div class="grid max-h-[60vh] grid-cols-1 gap-x-4 gap-y-3 overflow-y-auto p-5 text-[13.5px] sm:grid-cols-[140px_1fr]">
                <label for="w-name" class="sm:pt-2">{{ __('Name') }}</label>
                <div>
                    <input id="w-name" wire:model="form.name" placeholder="{{ __('default') }}" class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('form.name') ? 'border-crit' : 'border-line' }}">
                    @error('form.name')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
                </div>
                <label for="w-queue" class="sm:pt-2">{{ __('Queues') }}</label>
                <div>
                    <input id="w-queue" wire:model="form.queue" placeholder="{{ __('high,default') }}" class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('form.queue') ? 'border-crit' : 'border-line' }}">
                    @error('form.queue')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1 text-2xs text-muted">{{ __('Separate with commas; the first queue is processed first.') }}</p>@enderror
                </div>
                <label for="w-conn" class="sm:pt-2">{{ __('Queue connection') }}</label>
                <div>
                    <input id="w-conn" wire:model="form.connection" list="w-conns" placeholder="{{ $defaultConnection !== '' ? __('Default (:name)', ['name' => $defaultConnection]) : __('Default') }}" class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('form.connection') ? 'border-crit' : 'border-line' }}">
                    <datalist id="w-conns">@foreach ($connections ?? ['database', 'redis', 'sqs', 'beanstalkd'] as $c)<option value="{{ $c }}"></option>@endforeach</datalist>
                    @error('form.connection')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1 text-2xs text-muted">{{ __('A connection from config/queue.php, not a database connection. Leave it empty to use QUEUE_CONNECTION from .env.') }}</p>@enderror
                </div>
                <label for="w-proc" class="sm:pt-2">{{ __('Process count') }}</label>
                <div><input id="w-proc" type="number" min="0" max="{{ \App\Livewire\Laravel\Sections\Queues::MAX_PROCESSES }}" wire:model="form.processes" class="{{ $num }} w-28 {{ $errors->has('form.processes') ? 'border-crit' : 'border-line' }}"></div>
                @foreach ($fields as $key => [$label, $hint])
                    <label for="w-{{ $key }}" class="sm:pt-2">{{ $label }}</label>
                    <div>
                        <div class="flex items-center gap-2"><input id="w-{{ $key }}" type="number" min="0" wire:model="form.{!! $key !!}" class="{{ $num }} w-28 {{ $errors->has('form.'.$key) ? 'border-crit' : 'border-line' }}"><span class="text-2xs text-muted">{{ $hint }}</span></div>
                        @error('form.'.$key)<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
                    </div>
                @endforeach
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('editing', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 失败的任务 --}}
    <x-modal :title="__('Failed jobs')" show="showingFailed" size="max-w-3xl">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Failed jobs') }}</h2>
        <div class="scroll-thin max-h-[60vh] overflow-auto">
            <table class="w-full min-w-[640px] text-[13px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Job') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Error') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Time') }}</th>
                        <th class="px-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @forelse ($failed ?? [] as $job)
                        <tr wire:key="fj-{{ $job['id'] }}">
                            <td class="py-2.5 pr-3 pl-5"><span class="font-mono">{{ $job['job'] ?: '—' }}</span><div class="text-2xs text-muted">{{ $job['connection'] }} · {{ $job['queue'] }}</div></td>
                            <td class="max-w-xs truncate px-3 py-2.5 text-muted" title="{{ $job['error'] }}">{{ $job['error'] }}</td>
                            <td class="px-3 py-2.5 whitespace-nowrap text-muted">{{ $job['failed_at'] }}</td>
                            <td class="space-x-3 px-3 py-2.5 text-right whitespace-nowrap">
                                <button type="button" wire:click="failedAction('retry', @js($job['id']))" class="text-muted hover:text-fg">{{ __('Try again') }}</button>
                                <button type="button" wire:click="failedAction('forget', @js($job['id']))" class="text-muted hover:text-crit">{{ __('Delete') }}</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-5 py-8 text-center text-muted">{{ __('No failed jobs.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
            @if (! empty($failed))
                <button type="button" wire:click="failedAction('retry')" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Retry all') }}</button>
                <button type="button" wire:click="failedAction('flush')" wire:confirm="{{ __('Delete all failed jobs? This cannot be undone.') }}" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] text-crit hover:bg-surface-2">{{ __('Delete all') }}</button>
            @endif
            <button type="button" wire:click="$set('showingFailed', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
        </div>
    </x-modal>
</div>
