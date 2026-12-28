@php
    use App\Enums\CertificateStatus;
    $date = fn ($d) => $d ? \App\Support\When::date($d) : null;
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $certBusy = $certificate?->status === CertificateStatus::Issuing;
    $certError = $certificate?->renew_error ?? $certificate?->last_error;
    $selfSigned = ($setup['setup_at'] ?? null) !== null && ($setup['certificate'] ?? '') === '';
@endphp
<div class="space-y-6">
    @if ($certBusy)
        <div wire:poll.3s hidden></div>
    @endif

    <div>
        <nav class="flex items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
            <a href="{{ route('mail.index') }}" wire:navigate class="flex items-center gap-1 hover:text-accent"><x-icon name="arrow-left" class="size-3.5" />{{ __('Email') }}</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <span class="text-fg">{{ __('Email settings') }}</span>
        </nav>
        <h1 class="mt-2 text-[22px] font-semibold tracking-tight">{{ __('Email settings') }}</h1>
        <p class="mt-1 text-[13px] text-muted">{{ __('The mail server\'s name, defaults for new mailboxes, the sending limit and webmail.') }}</p>
    </div>

    @include('livewire.mail.server-state')

    @if ($reverseDns)
        <p class="flex items-start gap-2 rounded-lg bg-warn-soft p-3 text-[13px]" role="alert"><x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />{{ $reverseDns }}</p>
    @endif

    <section class="rounded-xl border border-line bg-surface">
        <form wire:submit="save" class="max-w-3xl px-5 py-5 text-[13.5px]">
            <div class="divide-y divide-line">
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <label for="hostname" class="sm:pt-2">{{ __('Mail server name') }}</label>
                    <div>
                        <input id="hostname" wire:model="hostname" placeholder="{{ __('mail.example.com') }}" spellcheck="false" autocomplete="off"
                               class="{{ $field }} font-mono sm:w-80 {{ $errors->has('hostname') ? 'border-crit' : 'border-line' }}">
                        @error('hostname')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted"><x-t text="Mail clients connect with this name, and webmail opens at :hostname. The name's A record must point to this server; its certificate is obtained automatically."><x-slot:hostname><span class="font-mono">https://{{ $hostname ?: 'bu-ad' }}/</span></x-slot:hostname></x-t></p>
                        @enderror
                    </div>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <label for="defaultQuota" class="sm:pt-2">{{ __('New mailbox quota') }}</label>
                    <select id="defaultQuota" wire:model.number="defaultQuota" class="h-9 w-full rounded-md border border-line bg-surface px-2.5 sm:w-48">
                        @foreach ($quotas as $mb => $label)
                            <option value="{{ $mb }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <label for="hourlyLimit" class="sm:pt-2">{{ __('Hourly sending limit') }}</label>
                    <div>
                        <div class="flex items-center gap-2">
                            <input id="hourlyLimit" wire:model.number="hourlyLimit" inputmode="numeric"
                                   class="num h-9 w-28 rounded-md border bg-surface px-3 outline-none focus:border-accent {{ $errors->has('hourlyLimit') ? 'border-crit' : 'border-line' }}">
                            <span class="text-[13px] text-muted">{{ __('messages, per mailbox') }}</span>
                        </div>
                        @error('hourlyLimit')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('Keeps a mailbox with a stolen password from turning the server into a spam source. 0 means unlimited.') }}</p>
                        @enderror
                    </div>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <span class="sm:pt-0.5">{{ __('Webmail') }}</span>
                    <div>
                        <div class="space-y-2">
                            @foreach (['roundcube' => ['Roundcube', __('Widely used, with plugins; recommended.')], 'snappymail' => ['SnappyMail', __('Light, fast and clean-looking.')], 'off' => [__('Off'), __('Mail is reached only from mail apps.')]] as $key => [$label, $note])
                                <label class="flex items-start gap-2.5">
                                    <input type="radio" wire:model="webmail" value="{!! e($key) !!}" class="mt-0.5 size-4 accent-accent">
                                    <span>{{ $label }} <span class="text-muted">· {{ $note }}</span></span>
                                </label>
                            @endforeach
                        </div>
                        <p class="mt-2 text-2xs text-muted">{{ __('The webmail address stays the same, and the panel opens a mailbox with one click. Switching apps does not carry contacts and settings over; the previous app\'s data stays on the server. Webmail runs on the sites\' web server with its own PHP pool, apart from the panel.') }}</p>
                    </div>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <span>{{ __('New sites') }}</span>
                    <div>
                        <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="auto" class="size-4 accent-accent">{{ __('Turn on email for new sites automatically') }}</label>
                        <p class="mt-1 ml-[26px] text-2xs text-muted">{{ __('When a site is created, email is turned on for its domain and the DNS records are written; you create the mailboxes.') }}</p>
                    </div>
                </div>
            </div>
            <div class="mt-5">
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
            </div>
        </form>
    </section>

    <section class="rounded-xl border border-line bg-surface">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Mail server certificate') }}</h2>
        @if ($savedHostname === null)
            <p class="px-5 py-6 text-[13.5px] text-muted">{{ __('Save the mail server\'s name first to get a certificate.') }}</p>
        @else
            <dl class="divide-y divide-line px-5 text-[13.5px]">
                <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <dt class="text-muted">{{ __('Status') }}</dt>
                    <dd class="flex flex-wrap items-center gap-2">
                        @if ($certificate)
                            <x-status-badge :status="$certificate->state()" />
                        @else
                            <x-status-badge :status="new \App\Support\Badge(__('No certificate'), 'muted')" />
                        @endif
                        @if ($selfSigned)
                            <span class="text-2xs text-muted">{{ __('A self-signed certificate is used for now; clients may show a warning.') }}</span>
                        @endif
                    </dd>
                </div>
                <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <dt class="text-muted">{{ __('Name') }}</dt>
                    <dd class="font-mono text-[13px]">{{ $savedHostname }}</dd>
                </div>
                @if ($certificate?->isInstalled())
                    <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <dt class="text-muted">{{ __('Valid until') }}</dt>
                        <dd class="num">{{ $date($certificate->not_before) }} – {{ $date($certificate->not_after) }}
                            <span class="text-muted">· {{ $certificate->isExpired() ? __('expired') : __(':days_left day left|:days_left days left', ['days_left' => $certificate->daysLeft()]) }}</span></dd>
                    </div>
                @endif
                @if ($certError && ! $certBusy)
                    <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                        <dt class="text-muted">{{ $certificate->renew_error ? __('Last renewal') : __('Error') }}</dt>
                        <dd class="break-words">{{ $certError }}</dd>
                    </div>
                @endif
            </dl>
            <div class="border-t border-line px-5 py-3">
                <button type="button" wire:click="issueCertificate" @disabled($certBusy || ($setup['setup_at'] ?? null) === null)
                        class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2 disabled:cursor-not-allowed disabled:opacity-40">
                    <x-icon :name="$certBusy ? 'loader-circle' : 'refresh-cw'" @class(['animate-spin' => $certBusy]) />
                    {{ $certificate?->isInstalled() ? __('Renew now') : __('Get a Let\'s Encrypt certificate') }}
                </button>
                @if (($setup['setup_at'] ?? null) === null)
                    <p class="mt-1.5 text-2xs text-muted">{{ __('The certificate is obtained automatically once the mail server is installed.') }}</p>
                @endif
            </div>
        @endif
    </section>
</div>
