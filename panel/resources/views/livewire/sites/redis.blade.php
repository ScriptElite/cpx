@php
    $copy = fn (string $value) => '<button type="button" x-data="{ done: false }" @click="navigator.clipboard.writeText('.e(json_encode($value)).'); done = true; setTimeout(() => done = false, 1500)" class="shrink-0 text-[12.5px] text-accent hover:underline"><span x-show="!done">'.e(__('Copy')).'</span><span x-show="done" x-cloak>'.e(__('Copied')).'</span></button>';
    $password = $credentials['password'] ?? '';
    $port = $credentials['port'] ?? 0;
    $php = "\$redis = new Redis();\n\$redis->connect('127.0.0.1', {$port});\n\$redis->auth('{$password}');\nvar_dump(\$redis->ping());";
    $wordpress = "define('WP_REDIS_HOST', '127.0.0.1');\ndefine('WP_REDIS_PORT', {$port});\ndefine('WP_REDIS_PASSWORD', '{$password}');\ndefine('WP_REDIS_DATABASE', 0);";
@endphp
<div class="space-y-6">
    <div>
        <x-site-header :site="$site" active="redis" :tool="__('Redis')" />
        <h1 class="mt-6 text-[18px] font-semibold tracking-tight">{{ __('Redis') }}</h1>
        <p class="mt-1 max-w-3xl text-[13px] text-muted">{{ __('A separate Redis instance for this site, reachable only from this server. A CMS or application can use it as a cache without sharing data with other sites.') }}</p>
    </div>

    @if ($errors->any())
        <p class="rounded-lg border border-crit/30 bg-crit-soft px-4 py-3 text-[13px]">{{ $errors->first() }}</p>
    @endif

    @unless ($installed)
        <section class="rounded-xl border border-warn/30 bg-warn-soft px-5 py-4 text-[13.5px]">
            <p class="font-medium">{{ __('Redis is not installed on this server.') }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('Install it from Software once; Cpx then keeps a separate instance for each site that uses it.') }}</p>
            @if (auth()->user()->is_admin)
                <a href="{{ route('components.index') }}" wire:navigate class="mt-2 inline-flex items-center gap-1 text-[13px] text-accent hover:underline">{{ __('Open Software') }}<x-icon name="chevron-right" class="size-3.5" /></a>
            @endif
        </section>
    @elseif ($credentials === null)
        <section class="rounded-xl border border-line bg-surface px-5 py-6">
            <p class="text-[13.5px]">{{ __('No Redis instance for this site yet.') }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('Starting it creates a password-protected instance and shows the details to paste into the CMS.') }}</p>
            <button type="button" wire:click="enable" wire:loading.attr="disabled" class="mt-4 inline-flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">
                <x-icon name="play" class="size-4" />{{ __('Start Redis') }}
            </button>
        </section>
    @else
        <section class="min-w-0 rounded-xl border border-line bg-surface">
            <div class="divide-y divide-line px-5 text-[13.5px]">
                @if ($app !== null)
                    <p class="py-4 text-[13px] text-muted">{{ __('This site\'s Laravel application can use this instance; copy the settings into its .env on the application\'s Environment page.') }}</p>
                @endif
                <div class="grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <div>
                        <p class="font-medium">{{ __('Connection details') }}</p>
                        <p class="mt-0.5 text-2xs text-muted">{{ __('The CMS runs on the same server, so the address is 127.0.0.1.') }}</p>
                    </div>
                    <dl class="min-w-0 divide-y divide-line rounded-lg border border-line">
                        @foreach ([__('Host') => '127.0.0.1', __('Port') => (string) $port, __('Database') => '0'] as $label => $value)
                            <div class="flex items-center gap-3 px-3 py-2">
                                <dt class="w-28 shrink-0 text-muted sm:w-36">{{ $label }}</dt>
                                <dd class="min-w-0 flex-1 font-mono text-[13px]">{{ $value }}</dd>
                                {!! $copy($value) !!}
                            </div>
                        @endforeach
                        <div x-data="{ show: false }" class="flex items-center gap-3 px-3 py-2">
                            <dt class="w-28 shrink-0 text-muted sm:w-36">{{ __('Password') }}</dt>
                            <dd class="min-w-0 flex-1 truncate font-mono text-[13px]" x-text="show ? @js($password) : '••••••••••••••••'"></dd>
                            <button type="button" @click="show = !show" class="shrink-0 text-[12.5px] text-accent hover:underline"><span x-show="!show">{{ __('Show') }}</span><span x-show="show" x-cloak>{{ __('Hide') }}</span></button>
                            {!! $copy($password) !!}
                        </div>
                    </dl>
                </div>

                <div class="grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <div>
                        <p class="font-medium">{{ __('PHP connection test') }}</p>
                        <p class="mt-0.5 text-2xs text-muted">{{ __('The site\'s PHP needs the redis extension; installing Redis under Software adds it to every PHP version.') }}</p>
                    </div>
                    <div class="min-w-0 space-y-3">
                        <div>
                            <div class="mb-1.5 flex items-center justify-between">
                                <span class="text-[13px] text-muted">PHP</span>
                                {!! $copy($php) !!}
                            </div>
                            <pre class="overflow-x-auto rounded-lg bg-surface-2 p-3 font-mono text-[12.5px] leading-relaxed">{{ $php }}</pre>
                        </div>
                        @if ($site->wordpress !== null)
                            <div>
                                <div class="mb-1.5 flex items-center justify-between">
                                    <span class="text-[13px] text-muted">{{ __('WordPress (wp-config.php)') }}</span>
                                    {!! $copy($wordpress) !!}
                                </div>
                                <pre class="overflow-x-auto rounded-lg bg-surface-2 p-3 font-mono text-[12.5px] leading-relaxed">{{ $wordpress }}</pre>
                            </div>
                        @endif
                    </div>
                </div>

                <div class="grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <div>
                        <p class="font-medium">{{ __('Delete the instance') }}</p>
                        <p class="mt-0.5 text-2xs text-muted">{{ __('The instance and its data are deleted; the CMS loses its cache until it is started again.') }}</p>
                    </div>
                    <div>
                        <button type="button" wire:click="disable" wire:loading.attr="disabled" wire:confirm="{{ __('Delete the Redis instance and all of its data?') }}" class="inline-flex h-8 items-center gap-2 rounded-md border border-crit/40 px-3 text-[13px] text-crit hover:bg-crit-soft">
                            <x-icon name="trash-2" class="size-3.5" />{{ __('Delete') }}
                        </button>
                    </div>
                </div>
            </div>
        </section>
    @endunless
</div>
