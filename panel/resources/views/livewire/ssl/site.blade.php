@php
    use App\Enums\CertificateStatus;
    $date = fn ($d) => $d ? \App\Support\When::date($d) : null;
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2 disabled:cursor-not-allowed disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:cursor-not-allowed disabled:opacity-40';
    $siteBusy = $site->status->isBusy();
@endphp
<div class="space-y-6">
    @if ($busy)
        <div wire:poll.2s hidden></div>
    @endif

    <div>
        <x-site-header :site="$site" active="security" :tool="__('SSL certificate')" />
        <h1 class="mt-6 text-[18px] font-semibold tracking-tight">{{ __('SSL certificate') }}</h1>
        <p class="mt-1 text-[13px] text-muted">
            <x-t text="HTTPS certificate for :domain. Let's Encrypt certificates renew automatically :config days before they expire." :with="['config' => config('cpx.ssl.renew_days')]"><x-slot:domain><span class="font-mono">{{ $site->domain }}</span></x-slot:domain></x-t>
        </p>
    </div>

    {{-- 尚未签发证书的请求 --}}
    @if ($pending)
        @php
            [$tone, $title] = match ($pending->status) {
                CertificateStatus::Issuing => ['info', __('Getting a Let\'s Encrypt certificate')],
                CertificateStatus::WaitingDns => ['warn', __('Certificate waiting for DNS')],
                default => ['crit', __('Couldn\'t get the certificate')],
            };
        @endphp
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span @class(['absolute inset-y-0 left-0 w-1', 'bg-info' => $tone === 'info', 'bg-warn' => $tone === 'warn', 'bg-crit' => $tone === 'crit'])></span>
            @if ($tone === 'info')
                <x-icon name="loader-circle" class="animate-spin text-info" />
            @else
                <x-icon name="triangle-alert" @class(['text-warn' => $tone === 'warn', 'text-crit' => $tone === 'crit']) />
            @endif
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ $title }}</p>
                @if ($pending->status === CertificateStatus::Issuing)
                    <p class="mt-0.5 text-[13px] text-muted">
                        <x-t text="Validating :domains with :challenge. This takes from a few seconds to a minute." :with="['challenge' => $pending->challenge === 'dns-01' ? __('with a DNS record') : __('through the web server')]"><x-slot:domains><span class="font-mono">{{ implode(', ', $pending->domains) }}</span></x-slot:domains></x-t>
                    </p>
                @elseif ($pending->last_error)
                    <p class="mt-0.5 text-[13px] break-words text-muted">{{ $pending->last_error }}</p>
                @endif
            </div>
            @if ($pending->status !== CertificateStatus::Issuing)
                <button type="button" wire:click="openRequest" @disabled($siteBusy) class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2 disabled:opacity-40">
                    <x-icon name="refresh-cw" class="size-3.5" />{{ __('Try again') }}
                </button>
            @endif
        </div>
    @endif

    @if ($certificate?->renew_error)
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-warn"></span>
            <x-icon name="triangle-alert" class="text-warn" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('The certificate couldn\'t be renewed. The current certificate keeps working until :not_after.', ['not_after' => $date($certificate->not_after)]) }}</p>
                <p class="mt-0.5 text-[13px] break-words text-muted">{{ $certificate->renew_error }}</p>
            </div>
            <button type="button" wire:click="renew" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">
                <x-icon name="refresh-cw" class="size-3.5" />{{ __('Try again') }}
            </button>
        </div>
    @endif

    @if ($site->status === \App\Enums\SiteStatus::Failed)
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-crit"></span>
            <x-icon name="triangle-alert" class="text-crit" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('The HTTPS settings couldn\'t be applied to the web server. The previous settings were restored.') }}</p>
                <p class="mt-0.5 font-mono text-[12.5px] break-words text-muted">{{ $site->last_error }}</p>
            </div>
            <a href="{{ route('sites.show', $site) }}" wire:navigate class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">{{ __('Go to the site') }}</a>
        </div>
    @endif

    {{-- 证书 --}}
    <section class="rounded-xl border border-line bg-surface">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Certificate') }}</h2>
        @if ($certificate && $certificate->isInstalled())
            <dl class="divide-y divide-line px-5 text-[13.5px]">
                <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <dt class="text-muted">{{ __('Status') }}</dt>
                    <dd><x-status-badge :status="$certificate->state()" /></dd>
                </div>
                <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <dt class="text-muted">{{ __('Names covered') }}</dt>
                    <dd class="font-mono text-[13px] break-all">{{ implode(', ', $certificate->domains) }}</dd>
                </div>
                <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <dt class="text-muted">{{ __('Issuer') }}</dt>
                    <dd>{{ $certificate->issuerLabel() }}@if (! $certificate->isLetsEncrypt()) <span class="text-muted">{{ __('· uploaded') }}</span>@endif</dd>
                </div>
                <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <dt class="text-muted">{{ __('Valid until') }}</dt>
                    <dd class="num">{{ $date($certificate->not_before) }} – {{ $date($certificate->not_after) }}
                        <span class="text-muted">· {{ $certificate->isExpired() ? __('expired') : __(':days_left day left|:days_left days left', ['days_left' => $certificate->daysLeft()]) }}</span></dd>
                </div>
                <div class="grid gap-1 py-3 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <dt class="text-muted">{{ __('Automatic renewal') }}</dt>
                    <dd>
                        @if ($certificate->isLetsEncrypt())
                            <label class="flex items-center gap-2">
                                <input type="checkbox" @checked($certificate->auto_renew) wire:change="setAutoRenew($event.target.checked)" class="size-4 accent-accent">
                                {{ __('Renew :config days before expiry', ['config' => config('cpx.ssl.renew_days')]) }}
                            </label>
                        @else
                            <span class="text-muted">{{ __('Uploaded certificates are renewed by hand: upload the new one when you get it.') }}</span>
                        @endif
                    </dd>
                </div>
            </dl>
            <div class="flex flex-wrap gap-2 border-t border-line px-5 py-3">
                @if ($certificate->isLetsEncrypt())
                    <button type="button" wire:click="renew" @disabled($busy) class="{{ $btn }}"><x-icon name="refresh-cw" />{{ __('Renew now') }}</button>
                @else
                    <button type="button" wire:click="openRequest" @disabled($busy) class="{{ $btn }}"><x-icon name="shield-check" />{{ __('Switch to Let\'s Encrypt') }}</button>
                @endif
                <button type="button" wire:click="openUpload" @disabled($busy) class="{{ $btn }}"><x-icon name="hard-drive-upload" />{{ __('Upload certificate') }}</button>
                @if ($certificate->isLetsEncrypt())
                    <button type="button" wire:click="openRequest" @disabled($busy) class="{{ $btn }}">{{ __('Change coverage') }}</button>
                @endif
                <button type="button" wire:click="$set('confirmingRemove', true)" @disabled($busy) class="ml-auto h-9 rounded-md px-3.5 text-[13.5px] text-crit hover:bg-surface-2 disabled:opacity-40">{{ __('Remove certificate') }}</button>
            </div>
        @else
            <div class="px-5 py-10 text-center">
                <p class="font-medium">{{ __('This site has no certificate') }}</p>
                <p class="mt-1 text-[13px] text-muted"><x-t text="For now the site only opens over :part. Let's Encrypt certificates are free and renew automatically."><x-slot:part><span class="font-mono">http://</span></x-slot:part></x-t></p>
                <div class="mt-4 flex flex-wrap justify-center gap-2">
                    <button type="button" wire:click="openRequest" @disabled($busy) class="{{ $primary }}"><x-icon name="shield-check" />{{ __('Get a Let\'s Encrypt certificate') }}</button>
                    <button type="button" wire:click="openUpload" @disabled($busy) class="{{ $btn }}"><x-icon name="hard-drive-upload" />{{ __('Upload certificate') }}</button>
                </div>
            </div>
        @endif
    </section>

    {{-- HTTPS 设置 --}}
    <section class="rounded-xl border border-line bg-surface">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('HTTPS settings') }}</h2>
        <div class="grid items-start gap-2 px-5 py-4 text-[13.5px] sm:grid-cols-[220px_1fr] sm:gap-6">
            <span>{{ __('HTTP redirect') }}</span>
            <div>
                <label class="flex items-center gap-2.5">
                    <input type="checkbox" @checked($site->https_redirect) @disabled($siteBusy) wire:change="setRedirect($event.target.checked)" class="size-4 accent-accent">
                    {{ __('Permanently redirect HTTP requests to HTTPS (301)') }}
                </label>
                <p class="mt-1 ml-[26px] text-2xs text-muted">
                    @if ($site->hasHttps())
                        {{ __('Let\'s Encrypt validation requests are not redirected, so renewal always works.') }}
                    @else
                        {{ __('Applied once the certificate is installed.') }}
                    @endif
                </p>
            </div>
        </div>
    </section>

    {{-- Let's Encrypt --}}
    <x-modal :title="__('Get a Let\'s Encrypt certificate')" show="requesting">
        <form wire:submit="requestCertificate">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Get a Let\'s Encrypt certificate') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <p class="text-muted"><x-t text="Domain: :domain"><x-slot:domain><span class="font-mono text-fg">{{ $site->domain }}</span></x-slot:domain></x-t></p>
                @if ($otherNames = array_slice($site->hostnames(), 1))
                    <label class="flex items-start gap-2.5">
                        <input type="checkbox" wire:model="includeAliases" class="mt-0.5 size-4 accent-accent">
                        <span>{{ __('Also cover the extra names:') }} <span class="font-mono">{{ implode(', ', $otherNames) }}</span></span>
                    </label>
                @endif
                <div>
                    <label @class(['flex items-center gap-2.5', 'opacity-50' => ! $zone])>
                        <input type="checkbox" wire:model="wildcard" @disabled(! $zone) class="size-4 accent-accent">
                        <x-t text="Wildcard certificate (:domain)"><x-slot:domain><span class="font-mono">*.{{ $site->domain }}</span></x-slot:domain></x-t>
                    </label>
                    <p class="mt-1 ml-[26px] text-2xs text-muted">
                        @if ($zone)
                            <x-t text="Covers every subdomain; validated by writing a temporary record to the :name DNS zone on this server."><x-slot:name><span class="font-mono">{{ $zone->name }}</span></x-slot:name></x-t>
                        @else
                            {{ __('A wildcard certificate is validated with a DNS record; it can\'t be used because this domain\'s DNS is not on this server.') }}
                        @endif
                    </p>
                </div>
                <p class="text-2xs text-muted">{{ __('If the domain\'s DNS doesn\'t point to this server, Cpx waits without contacting Let\'s Encrypt and retries every hour.') }}</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('requesting', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Get certificate') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 上传 --}}
    <x-modal :title="__('Upload certificate')" show="uploading" size="max-w-2xl">
        <form wire:submit="upload">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Upload certificate') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <p class="text-muted"><x-t text="Paste the files from your certificate provider in PEM format. Cpx checks that the key belongs to the certificate and that it covers :domain."><x-slot:domain><span class="font-mono">{{ $site->domain }}</span></x-slot:domain></x-t></p>
                @foreach ([['certificatePem', __('Certificate (CRT)'), '-----BEGIN CERTIFICATE-----', 6], ['privateKeyPem', __('Private key (KEY)'), '-----BEGIN PRIVATE KEY-----', 6], ['chainPem', __('Intermediate certificates (CA bundle, optional)'), '-----BEGIN CERTIFICATE-----', 4]] as [$field, $label, $hint, $rows])
                    <div>
                        <label for="{{ $field }}" class="mb-1.5 block">{{ $label }}</label>
                        <textarea id="{{ $field }}" wire:model="{!! $field !!}" rows="{{ $rows }}" spellcheck="false" autocomplete="off" placeholder="{{ $hint }}"
                                  class="w-full rounded-md border bg-surface px-3 py-2 font-mono text-[12px] outline-none focus:border-accent {{ $errors->has($field) ? 'border-crit' : 'border-line' }}"></textarea>
                        @error($field) <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                @endforeach
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('uploading', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="upload" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Upload and use') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 移除 --}}
    <x-modal :title="__('Remove certificate')" show="confirmingRemove" size="max-w-md">
        <div class="p-5 text-[13.5px]">
            <p class="font-semibold">{{ __('Remove the certificate?') }}</p>
            <p class="mt-1 text-[13px] text-muted"><x-t text=":domain will only open over :part; visitors coming over HTTPS will see an error. You can undo this within 10 minutes."><x-slot:domain><span class="font-mono">{{ $site->domain }}</span></x-slot:domain><x-slot:part><span class="font-mono">http://</span></x-slot:part></x-t></p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('confirmingRemove', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="remove" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Remove') }}</button>
            </div>
        </div>
    </x-modal>
</div>
