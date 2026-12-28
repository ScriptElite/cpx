@php
    use App\Livewire\Laravel\Sections\Processes;
    use App\Models\LaravelProcess;
    use App\Support\Badge;
    $operate = auth()->user()->canOnApp($app, 'operate');
    $link = 'text-[13px] text-muted hover:text-fg';
    $domain = $app->site->domain;
    $badge = function (?LaravelProcess $p) use ($states, $syncing, $known) {
        if ($p === null || ! $p->enabled) {
            return new Badge(__('Off'), 'muted');
        }
        if ($syncing) {
            return new Badge(__('Applying'), 'info', true);
        }
        $state = $states[$p->name]['state'] ?? null;

        return match (true) {
            ! $known => new Badge(__('Unknown'), 'muted'),
            $state === 'active' => new Badge(__('Running'), 'ok'),
            in_array($state, ['activating', 'reloading'], true) => new Badge(__('Starting'), 'info', true),
            default => new Badge(__('Not running'), 'crit'),
        };
    };
    $info = [
        'horizon' => ['Horizon', __('Queue dashboard and worker management. When on, Horizon processes the queues; the workers in the Queues section stop.')],
        'octane' => ['Octane', __('A server that keeps the application in memory. When on, Nginx passes requests to Octane; it serves static files itself.')],
        'reverb' => ['Reverb', __('WebSocket server. Nginx passes the /app and /apps paths to Reverb.')],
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
            <span class="text-crit">{{ __('The process settings could not be applied on the server:') }} <span class="font-mono">{{ $app->processes_error }}</span></span>
            @if ($operate)<button type="button" wire:click="retrySync" class="ml-auto text-accent hover:underline">{{ __('Try again') }}</button>@endif
        </div>
    @endif

    @if ($operate)
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            <button type="button" wire:click="edit" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2"><x-icon name="plus" />{{ __('Add process') }}</button>
            @if ($syncing)
                <span class="ml-auto flex items-center gap-2 text-[13px] text-muted"><x-icon name="loader-circle" class="animate-spin" />{{ __('Applying on the server') }}</span>
            @endif
        </div>
    @endif

    <div class="relative overflow-x-auto">
        <table class="w-full min-w-[720px] text-[13.5px]">
            <thead>
                <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                    <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Process') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Detail') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Status') }}</th>
                    <th class="px-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($builtIn as $kind => $p)
                    @php
                        $package = Processes::PACKAGES[$kind];
                        $installed = $packages[$package] ?? null;
                        $on = $p?->enabled;
                    @endphp
                    <tr wire:key="p-{{ $kind }}" class="hover:bg-surface-2/60">
                        <td class="py-3 pr-3 pl-5 align-top font-medium">{{ $info[$kind][0] }}@if ($installed)<div class="font-mono text-2xs font-normal text-muted">{{ $installed }}</div>@endif</td>
                        <td class="px-3 py-3 text-muted">
                            @if ($on && $kind === 'octane')
                                <x-t text="Server: :octane_servers · :workers workers · each worker is renewed after :max_requests requests · :port" :with="['octane_servers' => LaravelProcess::OCTANE_SERVERS[$p->server] ?? $p->server, 'workers' => $p->workers ?: __('automatic'), 'max_requests' => $p->max_requests ?: __('unlimited')]"><x-slot:port><span class="font-mono">127.0.0.1:{{ $p->port }}</span></x-slot:port></x-t>
                            @elseif ($on && $kind === 'reverb')
                                <span class="font-mono">{{ $scheme === 'https' ? 'wss' : 'ws' }}://{{ $domain }}/app</span> · <span class="font-mono">127.0.0.1:{{ $p->port }}</span>
                                <div class="mt-0.5 text-2xs"><x-t text="In the app's .env file: :domain, :port, :scheme"><x-slot:domain><span class="font-mono">REVERB_HOST={{ $domain }}</span></x-slot:domain><x-slot:port><span class="font-mono">REVERB_PORT={{ $scheme === 'https' ? 443 : 80 }}</span></x-slot:port><x-slot:scheme><span class="font-mono">REVERB_SCHEME={{ $scheme }}</span></x-slot:scheme></x-t></div>
                            @elseif ($on && $kind === 'horizon')
                                <x-t text="Horizon processes the queues. Dashboard: :link"><x-slot:link><a href="{{ $scheme }}://{{ $domain }}/horizon" target="_blank" rel="noopener" class="font-mono text-accent hover:underline">/horizon</a></x-slot:link></x-t>
                                <div class="mt-0.5 text-2xs"><x-t text="The application's :part rule decides who may enter the dashboard."><x-slot:part><span class="font-mono">viewHorizon</span></x-slot:part></x-t></div>
                            @else
                                {{ $info[$kind][1] }}
                                @unless ($installed)
                                    <div class="mt-0.5 text-2xs"><x-t text=":package is not installed in the application. First run :package under Commands and deploy."><x-slot:package><span class="font-mono">{{ $package }}</span></x-slot:package><x-slot:package><span class="font-mono">{{ __('composer require :package', ['package' => $package]) }}</span></x-slot:package></x-t></div>
                                @endunless
                            @endif
                        </td>
                        <td class="px-3 py-3 align-top"><x-status-badge :status="$badge($p)" /></td>
                        <td class="space-x-3 px-3 py-3 text-right align-top whitespace-nowrap">
                            @if ($on)
                                <button type="button" wire:click="openLog(@js($p->name))" class="{{ $link }}">{{ __('Log') }}</button>
                                @if ($operate)
                                    <button type="button" wire:click="restart({{ $p->id }})" class="{{ $link }}">{{ __('Restart') }}</button>
                                    @if ($kind === 'octane')<button type="button" wire:click="edit({{ $p->id }})" class="{{ $link }}">{{ __('Settings') }}</button>@endif
                                    <button type="button" wire:click="disable({{ $p->id }})" class="{{ $link }} hover:text-crit">{{ __('Turn off') }}</button>
                                @endif
                            @elseif ($operate)
                                <button type="button" wire:click="enable('{{ $kind }}')" @disabled(! $installed && $known) class="text-[13px] text-accent hover:underline disabled:text-muted disabled:no-underline disabled:opacity-60">{{ __('Open') }}</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
                @foreach ($custom as $p)
                    <tr wire:key="p-{{ $p->id }}" class="hover:bg-surface-2/60">
                        <td class="py-3 pr-3 pl-5 align-top font-mono text-[13px] whitespace-nowrap">{!! e($p->name) !!}</td>
                        <td class="px-3 py-3 font-mono text-[12.5px] break-all text-muted">{{ $p->command }}</td>
                        <td class="px-3 py-3 align-top"><x-status-badge :status="$badge($p)" /></td>
                        <td class="space-x-3 px-3 py-3 text-right align-top whitespace-nowrap">
                            <button type="button" wire:click="openLog(@js($p->name))" class="{{ $link }}">{{ __('Log') }}</button>
                            @if ($operate)
                                @if ($p->enabled)
                                    <button type="button" wire:click="restart({{ $p->id }})" class="{{ $link }}">{{ __('Restart') }}</button>
                                    <button type="button" wire:click="disable({{ $p->id }})" class="{{ $link }}">{{ __('Turn off') }}</button>
                                @else
                                    <button type="button" wire:click="enableAgain({{ $p->id }})" class="text-[13px] text-accent hover:underline">{{ __('Open') }}</button>
                                @endif
                                <button type="button" wire:click="edit({{ $p->id }})" class="{{ $link }}">{{ __('Settings') }}</button>
                                <button type="button" wire:click="delete({{ $p->id }})" class="{{ $link }} hover:text-crit">{{ __('Delete') }}</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <p class="border-t border-line px-5 py-3 text-2xs text-muted"><x-t text="Processes run as systemd services with the site's account (:name), restart if they crash and restart with the new release after every deployment. The Nginx proxy and WebSocket settings are written automatically. Logs are under :domain."><x-slot:name><span class="font-mono">{{ $app->site->systemUser->name }}</span></x-slot:name><x-slot:domain><span class="font-mono">/var/log/cpx/laravel/{{ $domain }}/</span></x-slot:domain></x-t></p>

    {{-- 设置 --}}
    <x-modal :title="__('Process settings')" show="editing">
        <form wire:submit="save">
            @php $kind = $form['kind'] ?? 'custom'; @endphp
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $kind === 'octane' ? 'Octane' : ($processId ? __('Process settings') : __('Add process')) }}</h2>
            <div class="grid grid-cols-1 gap-x-4 gap-y-3 p-5 text-[13.5px] sm:grid-cols-[130px_1fr]">
                @if ($kind === 'octane')
                    <label for="o-server" class="sm:pt-2">{{ __('Server') }}</label>
                    <div>
                        <select id="o-server" wire:model="form.server" class="h-9 w-full rounded-md border border-line bg-surface px-2.5">
                            @foreach (LaravelProcess::OCTANE_SERVERS as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                        </select>
                        <p class="mt-1 text-2xs text-muted"><x-t text="For FrankenPHP run :part once; Swoole needs the PHP extension."><x-slot:part><span class="font-mono">php artisan octane:install --server=frankenphp</span></x-slot:part></x-t></p>
                    </div>
                    <label for="o-workers" class="sm:pt-2">{{ __('Worker count') }}</label>
                    <div>
                        <div class="flex items-center gap-2"><input id="o-workers" type="number" min="0" wire:model="form.workers" class="num h-9 w-28 rounded-md border bg-surface px-3 outline-none focus:border-accent {{ $errors->has('form.workers') ? 'border-crit' : 'border-line' }}"><span class="text-2xs text-muted">{{ __('0: as many as CPUs') }}</span></div>
                        @error('form.workers')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
                    </div>
                    <label for="o-max" class="sm:pt-2">{{ __('Request limit') }}</label>
                    <div>
                        <div class="flex items-center gap-2"><input id="o-max" type="number" min="0" wire:model="form.max_requests" class="num h-9 w-28 rounded-md border bg-surface px-3 outline-none focus:border-accent {{ $errors->has('form.max_requests') ? 'border-crit' : 'border-line' }}"><span class="text-2xs text-muted">{{ __('the worker is renewed after this many requests') }}</span></div>
                        @error('form.max_requests')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
                    </div>
                @else
                    <label for="c-name" class="sm:pt-2">{{ __('Name') }}</label>
                    <div>
                        <input id="c-name" wire:model="form.name" placeholder="{{ __('mqtt') }}" spellcheck="false" class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('form.name') ? 'border-crit' : 'border-line' }}">
                        @error('form.name')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
                    </div>
                    <label for="c-cmd" class="sm:pt-2">{{ __('Command') }}</label>
                    <div>
                        <input id="c-cmd" wire:model="form.command" placeholder="{{ __('php artisan mqtt:listen') }}" spellcheck="false" class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('form.command') ? 'border-crit' : 'border-line' }}">
                        @error('form.command')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1 text-2xs text-muted"><x-t text="Runs in the application folder. :part is the site's PHP :php_version." :with="['php_version' => $app->site->php_version]"><x-slot:part><span class="font-mono">php</span></x-slot:part></x-t></p>@enderror
                    </div>
                @endif
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('editing', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ $kind === 'octane' && ! $processId ? __('Activate') : __('Save') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 日志 --}}
    @if ($viewingLog && $logName)
        <x-modal :title="__('Process log')" show="viewingLog" size="max-w-3xl">
            <h2 class="flex h-12 items-center border-b border-line px-5 font-mono text-[14px] font-semibold">{{ __(':log_name log', ['log_name' => $logName]) }}</h2>
            <div class="p-5"><x-run-log :run="$logName" method="readProcessLog" :start="-1" class="h-96" /></div>
            <div class="flex justify-end border-t border-line px-5 py-3"><button type="button" wire:click="closeLog" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button></div>
        </x-modal>
    @endif
</div>
