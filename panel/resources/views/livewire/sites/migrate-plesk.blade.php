{{-- Plesk 服务器：通过 SSH 登录，然后选择要复制到这里的订阅。 --}}
@php
    use App\Support\Bytes;
@endphp
@if ($pleskServer === null)
    <div class="divide-y divide-line">
        <div class="{{ $row }} pt-0">
            <label for="pl-host" class="pt-2 font-medium">{{ __('Server') }}</label>
            <div>
                <div class="flex gap-2">
                    <input id="pl-host" wire:model="pleskHost" placeholder="plesk.example.com" autocomplete="off" spellcheck="false" class="{{ $field }} min-w-0 flex-1 font-mono">
                    <input wire:model="pleskPort" type="number" min="1" max="65535" aria-label="{{ __('SSH port') }}" class="{{ $field }} num w-20 font-mono">
                </div>
                @error('pleskHost') <p class="mt-1 text-2xs text-crit">{{ $message }}</p> @enderror
                @error('pleskPort') <p class="mt-1 text-2xs text-crit">{{ $message }}</p> @enderror
                <p class="mt-1 text-2xs text-muted">{{ __('The old Plesk server\'s name or IP address, and its SSH port.') }}</p>
            </div>
        </div>
        <div class="{{ $row }}">
            <label for="pl-user" class="pt-2 font-medium">{{ __('User') }}</label>
            <div>
                <input id="pl-user" wire:model="pleskUser" autocomplete="off" spellcheck="false" class="{{ $field }} w-full max-w-xs font-mono">
                @error('pleskUser') <p class="mt-1 text-2xs text-crit">{{ $message }}</p> @enderror
                <p class="mt-1 text-2xs text-muted">{{ __('root, or a user who can use sudo without a password.') }}</p>
            </div>
        </div>
        <div class="{{ $row }}">
            <p class="font-medium">{{ __('Sign-in') }}</p>
            <div class="space-y-3">
                <div class="flex flex-wrap gap-x-5 gap-y-2">
                    <label class="flex items-center gap-2"><input type="radio" wire:model.live="pleskAuth" value="key" class="accent-[rgb(var(--accent))]">{{ __('Cpx\'s SSH key') }}</label>
                    <label class="flex items-center gap-2"><input type="radio" wire:model.live="pleskAuth" value="password" class="accent-[rgb(var(--accent))]">{{ __('Password') }}</label>
                </div>
                @if ($pleskAuth === 'key')
                    @if ($publicKey ?? null)
                        @php $line = 'echo '.escapeshellarg($publicKey).' >> ~/.ssh/authorized_keys'; @endphp
                        <p class="text-2xs text-muted">{{ __('Run this line once on the old server, as this user:') }}</p>
                        <div class="flex items-start gap-3 rounded-lg border border-line bg-surface-2 px-3 py-2">
                            <span class="min-w-0 flex-1 font-mono text-[12.5px] break-all">{{ $line }}</span>{!! $copy($line) !!}
                        </div>
                    @else
                        <p class="text-2xs text-crit">{{ __('The server agent cannot be reached.') }}</p>
                    @endif
                @else
                    <input type="password" wire:model="pleskPassword" aria-label="{{ __('Password') }}" autocomplete="off" class="{{ $field }} w-full max-w-xs">
                    @error('pleskPassword') <p class="text-2xs text-crit">{{ $message }}</p> @enderror
                    <p class="text-2xs text-muted">{{ __('The password is kept, encrypted, only until the copy is done.') }}</p>
                @endif
            </div>
        </div>
    </div>
    <div class="flex justify-end">
        <button type="button" wire:click="connectPlesk" wire:loading.attr="disabled" class="{{ $primary }}">
            <x-icon name="plug" />
            <span wire:loading.remove wire:target="connectPlesk">{{ __('Connect') }}</span>
            <span wire:loading wire:target="connectPlesk">{{ __('Connecting…') }}</span>
        </button>
    </div>
    <div class="rounded-lg bg-surface-2 p-4 text-[13px]">
        <p class="font-medium">{{ __('How does it work?') }}</p>
        <ul class="mt-1.5 list-disc space-y-1 pl-5 text-muted">
            <li>{{ __('Cpx connects to the old server over SSH and reads the subscription with Plesk\'s own tools. You do not need a Plesk backup.') }}</li>
            <li>{{ __('Files, mailboxes and MySQL databases are copied to this server. Nothing changes on the old server.') }}</li>
            <li>{{ __('Plesk Obsidian (18) on Linux is needed. This server must be able to reach the old server\'s SSH port.') }}</li>
        </ul>
    </div>
@else
    <div class="flex flex-wrap items-start gap-x-4 gap-y-2 rounded-lg border border-line p-3">
        <x-icon name="server" class="mt-0.5 text-muted" />
        <div class="min-w-0 flex-1">
            <p><span class="font-mono">{{ $pleskServer['hostname'] ?: $pleskHost }}</span> <span class="text-muted">· Plesk {{ $pleskServer['version'] }}</span></p>
            <p class="mt-0.5 text-2xs text-muted">{{ __('SSH fingerprint') }} <span class="font-mono break-all">{{ $pleskServer['fingerprint'] }}</span></p>
        </div>
        <button type="button" wire:click="disconnectPlesk" class="text-[13px] text-accent hover:underline">{{ __('Another server') }}</button>
    </div>
    <div>
        <p class="mb-2 font-medium">{{ __('Subscriptions') }}</p>
        <div class="divide-y divide-line rounded-lg border border-line">
            @forelse ($pleskServer['subscriptions'] as $sub)
                <label wire:key="pl-{{ $sub['id'] }}" class="flex cursor-pointer items-start gap-3 px-3 py-2.5 hover:bg-surface-2/60">
                    <input type="radio" wire:model="pleskSubscription" value="{{ $sub['id'] }}" class="mt-1 accent-[rgb(var(--accent))]">
                    <span class="min-w-0 flex-1">
                        <span class="flex flex-wrap items-center gap-2">
                            <span class="font-mono">{{ $sub['domain'] }}</span>
                            @if ($sub['domains'] > 0)
                                <span class="rounded-full bg-surface-2 px-1.5 py-0.5 text-2xs text-muted">{{ trans_choice('{1} +:count additional domain|[2,*] +:count additional domains', $sub['domains'], ['count' => $sub['domains']]) }}</span>
                            @endif
                        </span>
                        <span class="mt-0.5 block text-2xs text-muted">
                            <span class="font-mono">{{ $sub['user'] }}</span>
                            @if ($sub['owner'] !== '') · {{ __('Customer: :name', ['name' => $sub['owner']]) }}@endif
                        </span>
                    </span>
                    <span class="num shrink-0 text-2xs text-muted">{{ Bytes::format($sub['size']) }}</span>
                </label>
            @empty
                <p class="px-3 py-4 text-center text-[13px] text-muted">{{ __('This server has no subscription with web hosting.') }}</p>
            @endforelse
        </div>
        <p class="mt-2 text-2xs text-muted">{{ __('The subscription you choose is first copied to this server; you choose what moves afterwards. Nothing changes on the old server.') }}</p>
    </div>
    <div class="flex justify-end">
        <button type="button" wire:click="pullPlesk" wire:loading.attr="disabled" @disabled($pleskServer['subscriptions'] === []) class="{{ $primary }}">
            <x-icon name="download" />{{ __('Copy the subscription') }}
        </button>
    </div>
@endif
