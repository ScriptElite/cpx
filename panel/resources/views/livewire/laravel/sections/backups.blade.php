@php
    use App\Models\LaravelBackup;
    use App\Support\Badge;
    use App\Support\Bytes;
    use App\Support\When;
    $check = 'size-4 accent-[rgb(var(--accent))]';
    $link = 'text-[13px] text-muted hover:text-fg';
    $plan = match ($app->backup_schedule) {
        'daily' => __('Every day at :backup_time', ['backup_time' => $app->backup_time]),
        'weekly' => __('Once a week, :backup_time', ['backup_time' => $app->backup_time]),
        default => __('No scheduled backup'),
    };
@endphp
<div>
    @if ($busy)
        <div wire:poll.3s hidden></div>
    @endif
    @if ($agentError)
        <p class="border-b border-line bg-crit-soft/40 px-5 py-2.5 text-[13px] text-crit">{{ $agentError }}</p>
    @endif
    @if ($restore)
        @php
            $tone = ['queued' => 'info', 'running' => 'info', 'succeeded' => 'ok', 'failed' => 'crit'][$restore->restore_status];
        @endphp
        <div class="relative flex flex-wrap items-center gap-3 border-b border-line py-2.5 pr-5 pl-6 text-[13px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-{{ $tone }}"></span>
            @if ($tone === 'info')<x-icon name="loader-circle" class="animate-spin text-info" />@endif
            <span class="min-w-0 flex-1">
                @switch($restore->restore_status)
                    @case('succeeded') {{ __('The :created_at backup was restored.', ['created_at' => When::withTime($restore->created_at)]) }} @break
                    @case('failed') <x-t text="Restore failed: :restore_error"><x-slot:restore_error><span class="font-mono">{{ $restore->restore_error }}</span></x-slot:restore_error></x-t> @break
                    @default {{ __('Restoring the :created_at backup.', ['created_at' => When::withTime($restore->created_at)]) }}
                @endswitch
            </span>
            <button type="button" wire:click="showLog({{ $restore->id }}, true)" class="text-accent hover:underline">{{ __('Log') }}</button>
            @if ($canUndoRestore && $manage)
                <button type="button" wire:click="undoRestore({{ $restore->id }})" class="text-accent hover:underline">{{ __('Undo') }}</button>
            @endif
        </div>
    @endif

    <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
        <button type="button" wire:click="openCreate" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110"><x-icon name="archive" />{{ __('Back up now') }}</button>
        <span class="ml-auto text-[13px] text-muted">{{ $plan }}@if ($app->backup_schedule !== 'off') {{ __('· the last :backup_keep backups are kept', ['backup_keep' => $app->backup_keep]) }} @endif · <button type="button" wire:click="openSchedule" class="text-accent hover:underline">{{ __('Plan') }}</button></span>
    </div>

    <div class="relative overflow-x-auto">
        <table class="w-full min-w-[680px] text-[13.5px]">
            <thead>
                <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                    <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Time') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Type') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Contents') }}</th>
                    <th class="px-3 py-2.5 text-right font-medium">{{ __('Size') }}</th>
                    <th class="px-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @forelse ($backups as $b)
                    <tr wire:key="b-{{ $b->id }}" class="hover:bg-surface-2/60">
                        <td class="py-3 pr-3 pl-5 whitespace-nowrap">{{ When::withTime($b->created_at) }}@if ($b->user_name)<div class="text-2xs text-muted">{{ $b->user_name }}</div>@endif</td>
                        <td class="px-3 py-3 whitespace-nowrap">{{ $b->kindLabel() }}@if ($b->kind === 'restore' && $b->note)<div class="text-2xs text-muted">{{ $b->note }}</div>@endif</td>
                        <td class="px-3 py-3 text-muted">
                            @if ($b->isRunning())
                                <x-status-badge :status="new Badge(__('Getting'), 'info', true)" />
                            @elseif ($b->status === 'failed')
                                <x-status-badge :status="new Badge(__('Failed'), 'crit')" /> <span class="ml-1 text-2xs break-words">{{ $b->error }}</span>
                            @else
                                {{ $b->partsLabel() ?: __('Empty') }}@if ($b->release) <x-t text="· release :release"><x-slot:release><span class="font-mono">{{ $b->release }}</span></x-slot:release></x-t>@endif
                                @if ($b->error)<div class="text-2xs text-warn">{{ __('Not taken: :error', ['error' => $b->error]) }}</div>@endif
                            @endif
                        </td>
                        <td class="num px-3 py-3 text-right whitespace-nowrap">{{ $b->size !== null && $b->status === 'succeeded' ? Bytes::format($b->size) : '—' }}</td>
                        <td class="space-x-3 px-3 py-3 text-right whitespace-nowrap">
                            @if ($b->status === 'succeeded')
                                <a href="{{ route('laravel.backup.download', ['app' => $app->id, 'backup' => $b->id]) }}" class="{{ $link }}">{{ __('Download') }}</a>
                                @if ($manage)<button type="button" wire:click="openRestore({{ $b->id }})" class="{{ $link }}">{{ __('Restore') }}</button>@endif
                            @else
                                <button type="button" wire:click="showLog({{ $b->id }})" class="{{ $link }}">{{ __('Log') }}</button>
                            @endif
                            @unless ($b->isRunning())
                                <button type="button" wire:click="delete({{ $b->id }})" class="{{ $link }} hover:text-crit">{{ __('Delete') }}</button>
                            @endunless
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-5 py-10 text-center"><p class="font-medium">{{ __('No backups yet') }}</p><p class="mt-1 text-[13px] text-muted">{{ __('Take the first backup with "Back up now" or choose a plan.') }}</p></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="border-t border-line px-5 py-3 text-2xs text-muted"><x-t text="Backups are kept on the server under :domain and only root can read them. This application is restored without touching the account's other sites. Cache, session and log files are not included."><x-slot:domain><span class="font-mono">/var/lib/cpx/backups/laravel/{{ $app->site->domain }}/</span></x-slot:domain></x-t></p>

    {{-- 立即备份 --}}
    <x-modal :title="__('Back up now')" show="creating" size="max-w-md">
        <form wire:submit="create">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Back up now') }}</h2>
            <div class="space-y-3 p-5 text-[13.5px]">
                @foreach (LaravelBackup::PARTS as $part => $label)
                    @continue($part === 'code' && ! $app->isManaged())
                    <label class="flex items-start gap-2.5"><input type="checkbox" value="{{ $part }}" wire:model="parts" class="mt-0.5 {{ $check }}">
                        <span>{{ $label }}<span class="block text-2xs text-muted">{{ ['code' => __('the live release\'s code, vendor included (node_modules excluded)'), 'env' => __('secret values included'), 'storage' => __('uploaded files; cache, sessions and logs excluded'), 'database' => __('mysqldump, pg_dump or the SQLite file')][$part] }}</span></span>
                    </label>
                @endforeach
                @error('parts')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('creating', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Back up') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 计划 --}}
    <x-modal :title="__('Backup plan')" show="scheduling" size="max-w-md">
        <form wire:submit="saveSchedule">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Backup plan') }}</h2>
            <div class="grid grid-cols-1 gap-x-4 gap-y-3 p-5 text-[13.5px] sm:grid-cols-[120px_1fr]">
                <label for="bk-schedule" class="sm:pt-2">{{ __('Frequency') }}</label>
                <select id="bk-schedule" wire:model.live="schedule" class="h-9 w-full rounded-md border border-line bg-surface px-2.5">
                    <option value="off">{{ __('Off') }}</option>
                    <option value="daily">{{ __('Every day') }}</option>
                    <option value="weekly">{{ __('Once a week') }}</option>
                </select>
                @if ($schedule !== 'off')
                    <label for="bk-time" class="sm:pt-2">{{ __('Time') }}</label>
                    <div>
                        <input id="bk-time" type="time" wire:model="time" class="num h-9 w-32 rounded-md border bg-surface px-3 outline-none focus:border-accent {{ $errors->has('time') ? 'border-crit' : 'border-line' }}">
                        @error('time')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1 text-2xs text-muted">{{ __('In server time (:config).', ['config' => config('cpx.timezone')]) }}</p>@enderror
                    </div>
                    <label for="bk-keep" class="sm:pt-2">{{ __('Kept') }}</label>
                    <div>
                        <div class="flex items-center gap-2"><input id="bk-keep" type="number" min="1" max="90" wire:model="keep" class="num h-9 w-24 rounded-md border bg-surface px-3 outline-none focus:border-accent {{ $errors->has('keep') ? 'border-crit' : 'border-line' }}"><span class="text-2xs text-muted">{{ __('scheduled backups; older ones are deleted') }}</span></div>
                        @error('keep')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
                    </div>
                @endif
                <p class="text-2xs text-muted sm:col-span-2">{{ __('Scheduled backups include the code, .env, storage and the database. Manual backups stay until you delete them; the last :keep_deploy pre-deployment backups are kept.', ['keep_deploy' => \App\Services\Laravel\Backups::KEEP_DEPLOY]) }}</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('scheduling', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 恢复 --}}
    <x-modal :title="__('Restore')" show="restoring" size="max-w-md">
        @if ($restoreBackup)
            <form wire:submit="restore">
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Restore the :created_at backup?', ['created_at' => When::withTime($restoreBackup->created_at)]) }}</h2>
                <div class="space-y-3 p-5 text-[13.5px]">
                    <p class="text-muted">{{ __('What you choose returns to its state in the backup; the account\'s other sites are not affected.') }}</p>
                    @foreach (LaravelBackup::PARTS as $part => $label)
                        @continue(! in_array($part, $restoreBackup->parts ?? [], true) || ($part === 'code' && ! $app->isManaged()))
                        <label class="flex items-center gap-2.5"><input type="checkbox" value="{{ $part }}" wire:model="restoreParts" class="{{ $check }}"><span>{{ $label }}@if ($part === 'code' && $restoreBackup->release) <span class="text-2xs text-muted">{{ __('(release :release)', ['release' => $restoreBackup->release]) }}</span>@endif</span></label>
                    @endforeach
                    @error('restoreParts')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
                    <label class="flex items-start gap-2.5 border-t border-line pt-3"><input type="checkbox" wire:model="safety" class="mt-0.5 {{ $check }}"><span>{{ __('Back up the current state first') }}<span class="block text-2xs text-muted">{{ __('Recommended, so you can undo the restore.') }}</span></span></label>
                </div>
                <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('restoring', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Restore') }}</button>
                </div>
            </form>
        @endif
    </x-modal>

    {{-- 日志 --}}
    @if ($viewingLog && $logRun)
        <x-modal :title="__('Log')" show="viewingLog" size="max-w-2xl">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $logTitle }}</h2>
            <div class="p-5"><x-run-log :run="$logRun" /></div>
            <div class="flex justify-end border-t border-line px-5 py-3"><button type="button" wire:click="closeLog" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button></div>
        </x-modal>
    @endif
</div>
