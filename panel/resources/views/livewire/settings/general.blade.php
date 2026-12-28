@php
    use App\Enums\CertificateStatus;
    use App\Models\Certificate;
    $date = fn ($d) => $d ? \App\Support\When::date($d) : null;
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $row = 'grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2 disabled:cursor-not-allowed disabled:opacity-40';
    $panelBusy = $panel?->status === CertificateStatus::Issuing;
    $error = $panel?->renew_error ?? $panel?->last_error;
    $host = $savedHostname !== '' ? $savedHostname : request()->getHost();
@endphp
<x-settings-page current="settings.general" :title="__('General')" :description="__('The panel\'s address, port, time zone and session length; the panel\'s own certificate.')">
    @if ($panelBusy)
        <div wire:poll.3s hidden></div>
    @endif

    @if ($portChange)
        @php $onNew = $requestPort === (int) $portChange['to']; @endphp
        <div class="rounded-xl border border-line bg-warn-soft px-5 py-4 text-[13.5px]" role="alert">
            <p class="flex items-start gap-3">
                <x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />
                <span class="flex-1">
                    <x-t text="The panel is open on both port :from and port :to right now."><x-slot:from><span class="num font-mono">{{ $portChange['from'] }}</span></x-slot:from><x-slot:to><span class="num font-mono">{{ $portChange['to'] }}</span></x-slot:to></x-t>
                    @if ($onNew)
                        {{ __('This page was opened from the new port; you can confirm the change.') }}
                    @else
                        <x-t text="Open the new address and confirm there: :link."><x-slot:link><a href="https://{{ $host }}:{{ $portChange['to'] }}{{ route('settings.general', absolute: false) }}" class="font-mono text-accent hover:underline">https://{{ $host }}:{{ $portChange['to'] }}</a></x-slot:link></x-t>
                    @endif
                    {{ __('If not confirmed by :until, the panel stays on port :from.', ['until' => \App\Support\When::time(\Illuminate\Support\Carbon::parse($portChange['until'])), 'from' => $portChange['from']]) }}
                </span>
            </p>
            <div class="mt-3 flex flex-wrap gap-2 pl-7">
                @if ($onNew)
                    <button type="button" wire:click="acceptPort" class="h-9 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110">{{ __('Confirm the new port') }}</button>
                @endif
                <button type="button" wire:click="revertPort" class="{{ $btn }}">{{ __('Cancel, stay on port :from', ['from' => $portChange['from']]) }}</button>
            </div>
        </div>
    @endif

    <section class="rounded-xl border border-line bg-surface">
        <form wire:submit="save" class="max-w-3xl px-5 py-5 text-[13.5px]">
            <div class="divide-y divide-line">
                <div class="{{ $row }}">
                    <label for="panel-name" class="sm:pt-2">{{ __('Control panel name') }}</label>
                    <div>
                        <input id="panel-name" wire:model="panelName" placeholder="cpx" autocomplete="off"
                               class="{{ $field }} sm:w-80 {{ $errors->has('panelName') ? 'border-crit' : 'border-line' }}">
                        @error('panelName')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('Shown in the sidebar and on the sign-in page. Leave empty to use cpx.') }}</p>
                        @enderror
                    </div>
                </div>
                <div class="{{ $row }}">
                    <label for="hostname" class="sm:pt-2">{{ __('Panel address') }}</label>
                    <div>
                        <input id="hostname" wire:model="hostname" placeholder="{{ __('panel.example.com') }}" spellcheck="false" autocomplete="off"
                               class="{{ $field }} font-mono sm:w-80 {{ $errors->has('hostname') ? 'border-crit' : 'border-line' }}">
                        @error('hostname')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('You open the panel with this name. When saved, a Let\'s Encrypt certificate is obtained; if the name does not point to this server, it is retried every hour.') }}</p>
                        @enderror
                    </div>
                </div>
                <div class="{{ $row }}">
                    <span class="sm:pt-2">{{ __('Panel port') }}</span>
                    <div>
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="num pt-0.5 font-mono text-[13px]">{{ $portNow }}</span>
                            <button type="button" wire:click="openPort" @disabled($portChange) class="text-[13px] text-accent hover:underline disabled:opacity-40 disabled:no-underline">{{ __('Change') }}</button>
                        </div>
                        <p class="mt-1.5 text-2xs text-muted">{{ __('The panel, phpMyAdmin and Adminer open on this port. When you change it, the old port stays open until you confirm from the new port.') }}</p>
                    </div>
                </div>
                <div class="{{ $row }}">
                    <label for="timezone" class="sm:pt-2">{{ __('Time zone') }}</label>
                    <div>
                        <select id="timezone" wire:model="timezone" class="{{ $field }} sm:w-80 {{ $errors->has('timezone') ? 'border-crit' : 'border-line' }}">
                            @foreach ($timezones as $zone)
                                <option value="{{ $zone }}">{{ str_replace('_', ' ', $zone) }}</option>
                            @endforeach
                        </select>
                        @error('timezone')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('The time of the server and the panel. Scheduled tasks, backups and the update check run by this time.') }}</p>
                        @enderror
                    </div>
                </div>
                <div class="{{ $row }}">
                    <label for="locale" class="sm:pt-2">{{ __('Language') }}</label>
                    <div>
                        <select id="locale" wire:model="locale" class="{{ $field }} sm:w-80 {{ $errors->has('locale') ? 'border-crit' : 'border-line' }}">
                            @foreach (\App\Support\Locales::all() as $code => $name)
                                <option value="{{ $code }}">{{ $name }}</option>
                            @endforeach
                        </select>
                        @error('locale')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('The default language of the panel and notifications. Everyone can choose their own language on the Account security page.') }}</p>
                        @enderror
                    </div>
                </div>
                <div class="{{ $row }}">
                    <label for="ssh-banner" class="sm:pt-2">{{ __('SSH login banner') }}</label>
                    <div>
                        <label class="flex cursor-pointer items-center gap-2">
                            <input id="ssh-banner" type="checkbox" wire:model="sshBanner" class="size-4 accent-accent">
                            <span>{{ __('Show a custom banner after interactive SSH sign-in') }}</span>
                        </label>
                        <textarea wire:model="sshBannerText" rows="8" spellcheck="false" class="mt-3 w-full resize-y rounded-md border bg-surface px-3 py-2 font-mono text-[12px] leading-relaxed outline-none focus:border-accent {{ $errors->has('sshBannerText') ? 'border-crit' : 'border-line' }}"></textarea>
                        <p class="mt-1.5 text-2xs text-muted">{{ __('Available variables: :variables', ['variables' => '{username}, {hostname}, {os}, {kernel}, {home}, {last_login}, {last_ip}']) }}</p>
                        <p class="mt-1 text-2xs text-muted">{{ __('Shown only to Cpx shell users. root, SFTP and non-interactive SSH commands keep their normal output.') }}</p>
                        @error('sshBannerText') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div class="{{ $row }}">
                    <label for="session" class="sm:pt-2">{{ __('Session length') }}</label>
                    <div>
                        <div class="flex items-center gap-2">
                            <input id="session" wire:model="sessionMinutes" inputmode="numeric" class="{{ str_replace('w-full', 'w-24', $field) }} num {{ $errors->has('sessionMinutes') ? 'border-crit' : 'border-line' }}">
                            <span class="text-[13px] text-muted">{{ __('minutes without activity and the session closes') }}</span>
                        </div>
                        @error('sessionMinutes') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div class="{{ $row }}">
                    <label for="remember" class="sm:pt-2">{{ __('Remember me length') }}</label>
                    <div>
                        <select id="remember" wire:model="rememberDays" class="{{ $field }} sm:w-40 {{ $errors->has('rememberDays') ? 'border-crit' : 'border-line' }}">
                            @foreach (\App\Services\Settings\PanelSettings::REMEMBER_CHOICES as $days)
                                <option value="{{ $days }}">{{ $days === 0 ? __('Off') : __(':count days', ['count' => $days]) }}</option>
                            @endforeach
                        </select>
                        @error('rememberDays')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('A browser that ticks "Remember me" on the sign-in page is not asked for the password for this long. It counts from the sign-in and does not grow with use. Off takes the box off the sign-in page and forgets the browsers remembered so far.') }}</p>
                        @enderror
                    </div>
                </div>
            </div>
            <div class="mt-5">
                <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110 disabled:opacity-50">{{ __('Save') }}</button>
            </div>
        </form>
    </section>

    <section class="rounded-xl border border-line bg-surface">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Panel certificate') }}</h2>
        <dl class="divide-y divide-line px-5 text-[13.5px]">
            <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                <dt class="text-muted">{{ __('Status') }}</dt>
                <dd>
                    @if ($panel)
                        <x-status-badge :status="$panel->state()" />
                    @else
                        <x-status-badge :status="new \App\Support\CertificateState(__('No certificate'), 'muted')" />
                    @endif
                </dd>
            </div>
            @if ($panel?->isInstalled())
                <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <dt class="text-muted">{{ __('Certificate') }}</dt>
                    <dd>
                        <span class="font-mono text-[13px]">{{ implode(', ', $panel->domains) }}</span>
                        <span class="block text-2xs text-muted">{{ $panel->source === Certificate::CUSTOM ? __('Uploaded certificate') : "Let's Encrypt" }} · {{ $date($panel->not_before) }} – {{ $date($panel->not_after) }} · {{ $panel->isExpired() ? __('expired') : __(':days_left day left|:days_left days left', ['days_left' => $panel->daysLeft()]) }}</span>
                        @if ($savedHostname !== '' && ! in_array($savedHostname, $panel->domains, true))
                            <span class="block text-2xs text-warn"><x-t text="The installed certificate is not for the panel address :host."><x-slot:host><span class="font-mono">{{ $savedHostname }}</span></x-slot:host></x-t></span>
                        @endif
                    </dd>
                </div>
            @endif
            @if ($error && ! $panelBusy)
                <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <dt class="text-muted">{{ $panel->renew_error ? __('Last renewal') : __('Error') }}</dt>
                    <dd class="break-words">{{ $error }}</dd>
                </div>
            @endif
        </dl>
        <div class="flex flex-wrap gap-2 border-t border-line px-5 py-3">
            <button type="button" wire:click="issuePanel" @disabled($panelBusy || $savedHostname === '') title="{{ $savedHostname === '' ? __('Save the panel address first') : '' }}" class="{{ $btn }}">
                <x-icon :name="$panelBusy ? 'loader-circle' : 'refresh-cw'" @class(['animate-spin' => $panelBusy]) />
                {{ $panel?->isInstalled() && $panel->isLetsEncrypt() ? __('Renew now') : __('Get a Let\'s Encrypt certificate') }}
            </button>
            <button type="button" wire:click="openUpload" @disabled($panelBusy) class="{{ $btn }}"><x-icon name="upload" />{{ __('Upload your own certificate') }}</button>
        </div>
    </section>

    {{-- 修改端口 --}}
    <x-modal :title="__('Change the panel port')" show="changingPort">
        <form wire:submit="savePort">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Change the panel port') }}</h2>
            <div class="space-y-3 p-5 text-[13.5px]">
                <div class="grid items-start gap-x-4 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]">
                    <label for="new-port" class="sm:pt-2">{{ __('New port') }}</label>
                    <div>
                        <input id="new-port" wire:model="port" inputmode="numeric" placeholder="9443" class="{{ $field }} num w-32 font-mono {{ $errors->has('port') ? 'border-crit' : 'border-line' }}">
                        @error('port') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                </div>
                <p class="text-[13px] text-muted">{{ __('The panel also opens on the new port; port :port_now stays open for :confirm_minutes minutes too. When you open it from the new address and confirm, the old port closes. If you do not confirm, the panel stays on port :port_now. If the firewall is on, the new port opens by itself; if there is another firewall in front of your server, open it there too.', ['port_now' => $portNow, 'confirm_minutes' => \App\Services\Settings\PanelSettings::CONFIRM_MINUTES]) }}</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('changingPort', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-50">
                    <span wire:loading.remove wire:target="savePort">{{ __('Open the new port') }}</span>
                    <span wire:loading wire:target="savePort">{{ __('Applying…') }}</span>
                </button>
            </div>
        </form>
    </x-modal>

    {{-- 上传证书 --}}
    <x-modal :title="__('Upload panel certificate')" show="uploading" size="max-w-2xl">
        <form wire:submit="uploadCertificate">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Upload panel certificate') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                @foreach (['certificate' => [__('Certificate'), '-----BEGIN CERTIFICATE-----'], 'privateKey' => [__('Private key'), '-----BEGIN PRIVATE KEY-----'], 'chain' => [__('Intermediate certificates'), __('optional')]] as $name => [$label, $placeholder])
                    <div>
                        <label for="up-{{ $name }}" class="mb-1.5 block">{{ $label }}</label>
                        <textarea id="up-{{ $name }}" wire:model="{!! $name !!}" rows="4" placeholder="{{ $placeholder }}" spellcheck="false"
                                  class="w-full rounded-md border bg-surface px-3 py-2 font-mono text-[12px] outline-none focus:border-accent {{ $errors->has($name) ? 'border-crit' : 'border-line' }}"></textarea>
                        @error($name) <p class="mt-1 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                @endforeach
                <p class="text-2xs text-muted">{{ __('An uploaded certificate does not renew by itself; upload a new one before it expires or return to Let\'s Encrypt. The private key is kept only on the server.') }}</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('uploading', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-50">
                    <span wire:loading.remove wire:target="uploadCertificate">{{ __('Install the certificate') }}</span>
                    <span wire:loading wire:target="uploadCertificate">{{ __('Installing…') }}</span>
                </button>
            </div>
        </form>
    </x-modal>
</x-settings-page>
