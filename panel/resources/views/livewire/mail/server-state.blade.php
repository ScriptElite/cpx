{{-- 邮件服务器的状态，仅在需要关注时显示。 --}}
@if ($server['state'] === 'installing')
    <div wire:poll.3s="refreshServer" hidden></div>
@endif
@if ($server['state'] !== 'ready')
    @php
        [$tone, $title, $text, $action] = match ($server['state']) {
            'installing' => ['info', __('Installing the mail server'), __('Postfix, Dovecot, Rspamd and webmail are being installed. When done, the waiting domains are applied automatically.'), null],
            'nohostname' => ['warn', __('The mail server is not installed'), __('First enter the mail server\'s name, for example mail.example.com. Mail clients and webmail use this name.'), __('Go to settings')],
            'missing' => ['warn', __('The mail server is not installed'), __('Your mailboxes are in the panel but this server does not receive mail yet. Cpx can install and configure Postfix, Dovecot, Rspamd and webmail.'), __('Install the mail server')],
            'stopped' => ['crit', __('The mail server is not running'), __('The configuration is in place but some services have stopped. Cpx can check the configuration and restart them.'), __('Repair and start')],
            'failed' => ['crit', __('The mail server could not be installed'), __('The previous settings were restored.'), __('Try again')],
            default => ['crit', __('The server agent cannot be reached'), __('Check it on the server with "systemctl status cpx-agent".'), null],
        };
        $stopped = collect($server['services'] ?? [])->reject(fn ($up) => $up)->keys();
    @endphp
    <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
        <span @class(["absolute inset-y-0 left-0 w-1", "bg-info" => $tone === "info", "bg-warn" => $tone === "warn", "bg-crit" => $tone === "crit"])></span>
        @if ($server['state'] === 'installing')
            <x-icon name="loader-circle" class="animate-spin text-info" />
        @else
            <x-icon name="triangle-alert" @class(["text-warn" => $tone === "warn", "text-crit" => $tone === "crit"]) />
        @endif
        <div class="min-w-0 flex-1">
            <p class="font-medium">{{ $title }}</p>
            <p class="mt-0.5 text-[13px] text-muted">{{ $text }}</p>
            @if ($stopped->isNotEmpty())
                <p class="mt-1 text-[13px] text-muted"><x-t text="Stopped services: :stopped"><x-slot:stopped><span class="font-mono">{{ $stopped->join(', ') }}</span></x-slot:stopped></x-t></p>
            @endif
            @if (! empty($server['error']))
                <p class="mt-1 font-mono text-[12.5px] break-words text-muted">{{ $server['error'] }}</p>
            @endif
        </div>
        @if ($action)
            <button type="button" wire:click="setupServer" class="flex h-8 items-center gap-2 rounded-md bg-accent px-3 text-[13px] font-medium text-accent-fg hover:brightness-110">
                {{ $action }}
            </button>
        @endif
    </div>
@endif
