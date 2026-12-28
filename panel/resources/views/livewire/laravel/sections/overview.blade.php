@php
    use App\Support\When;
    $pending = $queues ? collect($queues['sizes'] ?? [])->sum(fn ($s) => (int) ($s['size'] ?? 0)) : null;
    $failed = $queues['failed'] ?? null;
    $processes = $workers->sum('processes');
    $running = collect($status['workers'] ?? [])->where('state', 'active')->count();
    $maintenance = $status['maintenance'] ?? null;
    $schedule = $status['schedule'] ?? [];
    $row = 'flex justify-between gap-3 py-2';
@endphp
<div>
    @if ($agentError)
        <p class="border-b border-line bg-crit-soft/40 px-5 py-2.5 text-[13px] text-crit">{{ $agentError }}</p>
    @endif
    <div class="grid grid-cols-2 border-b border-line text-[13px] xl:grid-cols-4 [&>div]:border-line [&>div]:p-4 [&>div:nth-child(-n+2)]:border-b xl:[&>div]:border-b-0 [&>div:nth-child(odd)]:border-r xl:[&>div:not(:last-child)]:border-r">
        <div>
            <p class="text-2xs text-muted"><x-t text="Health (:health_path)"><x-slot:health_path><span class="font-mono">{{ $app->health_path }}</span></x-slot:health_path></x-t></p>
            <div wire:loading.remove wire:target="checkHealth">
                @if ($health === null)
                    <p class="mt-1 font-medium text-muted">{{ __('Unknown') }}</p>
                @elseif ($health['ok'] ?? false)
                    <p class="mt-1 font-medium text-ok">{{ $health['status'] }} · {{ $health['ms'] }} ms</p>
                @else
                    <p class="mt-1 font-medium text-crit">{{ ($health['status'] ?? 0) ? $health['status'] : ($health['error'] ?? __('No response')) }}</p>
                    @if ($health['location'] ?? null)
                        <p class="text-2xs text-muted">{{ __('Redirects to another address: :location', ['location' => $health['location']]) }}</p>
                    @endif
                @endif
                @if ($health && ($health['url'] ?? null) && parse_url($health['url'], PHP_URL_HOST) !== $app->site->domain)
                    <p class="truncate font-mono text-2xs text-muted" title="{{ $health['url'] }}">{{ $health['url'] }}</p>
                @endif
                @if ($checkedAt)
                    <p class="text-2xs text-muted">{{ __('as of :time', ['time' => $checkedAt]) }}</p>
                @endif
            </div>
            <p class="mt-1 items-center gap-1.5 font-medium text-muted" wire:loading.flex wire:target="checkHealth"><x-icon name="loader-circle" class="size-3.5 animate-spin" />{{ __('Checking…') }}</p>
            <button type="button" wire:click="checkHealth" wire:loading.attr="disabled" wire:target="checkHealth" class="text-2xs text-accent hover:underline disabled:opacity-50">{{ __('Check now') }}</button>
        </div>
        <div>
            <p class="text-2xs text-muted">{{ __('Live release') }}</p>
            @if ($live)
                <p class="mt-1 font-mono font-medium">{{ '#'.$live->number.($live->shortCommit() ? ' · '.$live->shortCommit() : '') }}</p>
                <span class="text-2xs text-muted">{{ When::withTime($live->finished_at) }}</span>
            @elseif ($app->isManaged())
                <p class="mt-1 font-mono font-medium">releases/{{ $app->current_release ?? '—' }}</p>
            @else
                <p class="mt-1 font-medium">{{ __('In place') }}</p>
                <span class="font-mono text-2xs text-muted">{{ $app->path }}</span>
            @endif
        </div>
        <div>
            <p class="text-2xs text-muted">{{ __('Queue') }}</p>
            @if ($processes === 0)
                <p class="mt-1 font-medium text-muted">{{ __('No workers') }}</p>
            @else
                <p class="mt-1 font-medium">{{ __(':pending waiting · :processes workers', ['pending' => $pending ?? '—', 'processes' => $processes]) }}</p>
            @endif
            @if ($failed)
                <button type="button" wire:click="$parent.show('queues')" class="text-2xs text-crit hover:underline">{{ __(':failed failed job|:failed failed jobs', ['failed' => $failed]) }}</button>
            @elseif ($processes > 0 && $running < $workers->where('processes', '>', 0)->count())
                <span class="text-2xs text-warn">{{ __('Some workers are not running') }}</span>
            @endif
        </div>
        <div>
            <p class="text-2xs text-muted">{{ __('Status') }}</p>
            @if ($maintenance)
                <p class="mt-1 font-medium text-warn">{{ __('In maintenance mode') }}</p>
                <button type="button" wire:click="$parent.show('maintenance')" class="text-2xs text-accent hover:underline">{{ __('Maintenance mode') }}</button>
            @else
                <p class="mt-1 font-medium">{{ __('Up') }}</p>
                <span class="text-2xs text-muted">{{ __('Scheduler :enabled', ['enabled' => ($schedule['enabled'] ?? false) ? __('on') : __('off')]) }}@if ($schedule['last_run'] ?? null) {{ __('· last run :last_run', ['last_run' => When::withTime(\Illuminate\Support\Carbon::parse($schedule['last_run']))]) }}@endif</span>
            @endif
        </div>
    </div>
    <div class="grid grid-cols-1 gap-6 p-5 text-[13.5px] lg:grid-cols-2">
        <div>
            <h2 class="mb-2 font-semibold">{{ __('Application details') }}</h2>
            <dl class="divide-y divide-line text-[13px]">
                <div class="{{ $row }}"><dt class="text-muted">Laravel / PHP</dt><dd>{{ $app->laravel_version ?? '—' }} / {{ $site->php_version }}
                    @if ($fits === true)<span class="text-ok">{{ __('· compatible') }}</span>@elseif ($fits === false)<span class="text-crit">{{ __('· incompatible') }}</span>@endif</dd></div>
                <div class="{{ $row }}"><dt class="text-muted">{{ __('composer.json PHP requirement') }}</dt><dd class="font-mono">{{ $app->php_requirement ?? '—' }}</dd></div>
                <div class="{{ $row }}"><dt class="text-muted">{{ __('Site root') }}</dt><dd class="font-mono">{{ $site->web_root ?? 'public_html' }}</dd></div>
                <div class="{{ $row }}"><dt class="text-muted">{{ __('Application folder') }}</dt><dd class="truncate font-mono" title="{{ $app->directory() }}">{{ $app->path }}</dd></div>
                @if ($app->isManaged())
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Shared') }}</dt><dd class="font-mono">storage/, .env</dd></div>
                @endif
                <div class="{{ $row }}"><dt class="text-muted">{{ __('Package manager') }}</dt><dd class="font-mono">{{ $app->package_manager ?? '—' }}</dd></div>
            </dl>
        </div>
        <div>
            <h2 class="mb-2 font-semibold">{{ __('Application settings') }}</h2>
            @if ($about)
                <dl class="divide-y divide-line text-[13px]">
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Environment') }}</dt><dd class="font-mono">{{ $about['environment'] ?? '—' }}</dd></div>
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Debugging (APP_DEBUG)') }}</dt>
                        <dd class="{{ ($about['debug'] ?? false) ? 'text-crit' : '' }}">{{ ($about['debug'] ?? false) ? __('On, visitors see error details') : __('Off') }}</dd></div>
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Database') }}</dt><dd class="font-mono">{{ $about['database'] ?? '—' }}@if ($app->database)
                        · @if (auth()->user()->is_admin || auth()->user()->isCustomer())<a href="{{ route('databases.show', $app->database) }}" wire:navigate class="text-accent hover:underline">{{ $app->database->name }}</a>@else{{ $app->database->name }}@endif
                        @if ($app->database->measured_at)<span class="font-sans text-muted">({{ \App\Support\Bytes::format($app->database->size_bytes) }})</span>@endif @endif</dd></div>
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Cache / session') }}</dt><dd class="font-mono">{{ $about['cache'] ?? '—' }} / {{ $about['session'] ?? '—' }}</dd></div>
                    <div class="{{ $row }}"><dt class="text-muted">{{ __('Queue connection') }}</dt><dd class="font-mono">{{ $about['queue'] ?? '—' }}</dd></div>
                    @isset($about['mail'])
                        <div class="{{ $row }}"><dt class="text-muted">{{ __('Email') }}</dt>
                            <dd class="min-w-0 text-right"><span class="font-mono">{{ ($about['mail']['mailer'] ?? '') ?: '—' }}</span>@if ($about['mail']['from'] ?? '') <span class="font-mono text-muted">· {{ $about['mail']['from'] }}</span>@endif
                                @if ($mailProblems)
                                    <span class="block text-warn">{{ __('Cannot send from this server') }}@if ($canFixMail) · <button type="button" wire:click="$parent.show('environment')" class="text-accent hover:underline">{{ __('Set up') }}</button>@endif</span>
                                @endif
                            </dd></div>
                    @endisset
                </dl>
                <button type="button" wire:click="$parent.show('environment')" class="mt-2 text-[13px] text-accent hover:underline">{{ __('Edit the .env file') }}</button>
            @else
                <p class="text-[13px] text-muted"><x-t text="The app couldn't report its settings right now. To see the error, check the :logs."><x-slot:logs><button type="button" wire:click="$parent.show('logs')" class="text-accent hover:underline">{{ __('logs') }}</button></x-slot:logs></x-t></p>
            @endif
        </div>
    </div>
</div>
