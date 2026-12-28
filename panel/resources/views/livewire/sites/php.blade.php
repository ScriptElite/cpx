@php
    use App\Models\Site;
    use App\Services\Php\PhpVersions;
    $busy = $site->status->isBusy();
    $input = 'h-9 rounded-md border border-line bg-surface px-2.5 font-mono text-[13px] disabled:opacity-60';
    $readonly = $busy || ! $canEdit;
    $hints = [
        Site::NGINX => __('Nginx serves static files and sends PHP requests to the site\'s own PHP-FPM pool. .htaccess files are not read.'),
        Site::APACHE => __('Nginx stands in front and serves static files; other requests go to Apache. .htaccess files (redirects, access rules) work. PHP still runs in the site\'s own PHP-FPM pool.'),
    ];
@endphp
<div class="space-y-6">
    @if ($busy)
        <div wire:poll.2s hidden></div>
    @endif

    <div>
        <x-site-header :site="$site" active="overview" :tool="__('PHP & Web Server')" />
        <div class="mt-6 flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-[18px] font-semibold tracking-tight">{{ __('PHP & Web Server') }}</h1>
        </div>
        <p class="mt-1 max-w-3xl text-[13px] text-muted"><x-t text="These settings apply only to :domain. They take effect as soon as you save; if the server does not accept them, the site keeps running with its previous settings."><x-slot:domain><span class="font-mono text-fg">{{ $site->domain }}</span></x-slot:domain></x-t></p>
    </div>

    @if ($agentError)
        <div class="rounded-xl border border-line bg-crit-soft px-5 py-3 text-[13.5px] text-crit" role="alert">{{ $agentError }}</div>
    @endif

    <form wire:submit="save" class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="grid grid-cols-1 gap-x-6 gap-y-5 p-5 text-[13.5px] md:grid-cols-[220px_1fr]">
            <label for="php-version" class="font-medium md:pt-2">{{ __('PHP version') }}</label>
            <div class="max-w-xl">
                <select id="php-version" wire:model.live="phpVersion" @disabled($busy) class="h-9 w-56 rounded-md border border-line bg-surface px-2.5">
                    @foreach ($versions as $v)
                        <option value="{{ $v }}">PHP {{ $v }}</option>
                    @endforeach
                </select>
                @error('phpVersion') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                @if (auth()->user()->is_admin)
                    <p class="mt-1.5 text-[13px] text-muted"><x-t text="For another version, install it from :link."><x-slot:link><a href="{{ route('services.index', ['tab' => 'php']) }}" wire:navigate class="text-accent hover:underline">{{ __('Services → PHP versions') }}</a></x-slot:link></x-t></p>
                @endif
            </div>

            <span class="font-medium md:pt-2" id="stack-label">{{ __('Web server') }}</span>
            <div class="max-w-xl" role="radiogroup" aria-labelledby="stack-label">
                <div class="grid gap-2">
                    @foreach (Site::STACKS as $key => $label)
                        @php $disabled = $key === Site::APACHE && ! $apacheInstalled && $site->web_server !== Site::APACHE; @endphp
                        <label @class(['flex gap-3 rounded-lg border p-3', 'border-accent bg-accent-soft' => $webServer === $key, 'border-line hover:bg-surface-2 cursor-pointer' => $webServer !== $key && ! $disabled, 'border-line opacity-60 cursor-not-allowed' => $disabled])>
                            <input type="radio" wire:model.live="webServer" value="{{ $key }}" @disabled($disabled || $busy) class="mt-0.5 size-4 accent-accent">
                            <span>
                                <span class="block font-medium">{{ $label }}{{ $key === Site::NGINX ? __(' (recommended)') : '' }}</span>
                                <span class="mt-0.5 block text-[12.5px] text-muted">{{ $hints[$key] }}</span>
                                @if ($disabled)
                                    <span class="mt-1 block text-[12.5px] text-muted">{{ __('Apache is not installed on the server.') }}@if (auth()->user()->is_admin) <a href="{{ route('components.index') }}" wire:navigate class="text-accent hover:underline">{{ __('Install it from Software') }}</a>.@endif</span>
                                @endif
                            </span>
                        </label>
                    @endforeach
                </div>
                @error('webServer') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                @if ($octane)
                    <p class="mt-2 text-[13px] text-muted">{{ __('Laravel Octane is on for this site; dynamic requests go to the application server.') }}</p>
                @endif
            </div>
        </div>
        <div class="border-t border-line">
            <h2 class="px-5 pt-4 text-[14.5px] font-semibold">{{ __('PHP settings') }}</h2>
            @if (! $canEdit)
                <p class="px-5 pt-1 text-[13px] text-muted">{{ __('Your plan does not allow changing PHP settings; the site runs with the server\'s defaults.') }}</p>
            @else
                <p class="px-5 pt-1 text-[13px] text-muted">{{ __('An empty field uses the server\'s value for PHP :php_version (grey text).', ['php_version' => $phpVersion]) }}</p>
            @endif
            <div class="grid grid-cols-1 gap-x-6 gap-y-5 p-5 text-[13.5px] md:grid-cols-[220px_1fr]">
                @foreach (PhpVersions::SITE_INI as $key => [$label, $type])
                    <label for="ini-{{ $key }}" class="font-medium md:pt-2">{{ $label }}</label>
                    <div class="max-w-xl">
                        <div class="flex flex-wrap items-center gap-2">
                            @if ($type === 'onoff')
                                <select id="ini-{{ $key }}" wire:model="ini.{{ $key }}" @disabled($readonly) class="{{ $input }} w-48">
                                    <option value="">{{ __('The server\'s (:key)', ['key' => ($serverValues[$key] ?? '') === 'On' || ($serverValues[$key] ?? '') === '1' ? __('on') : __('off')]) }}</option>
                                    <option value="On">{{ __('On') }}</option>
                                    <option value="Off">{{ __('Off') }}</option>
                                </select>
                            @else
                                <input id="ini-{{ $key }}" type="text" wire:model="ini.{{ $key }}" placeholder="{{ $serverValues[$key] ?? '' }}" @disabled($readonly) class="{{ $input }} w-40">
                            @endif
                            <span class="font-mono text-2xs text-muted">{{ $key }}</span>
                        </div>
                        @error('ini.'.$key) <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                        @if ($key === 'memory_limit' && $memoryCap)
                            <p class="mt-1.5 text-[13px] text-muted">{{ __('The plan limit is :memory_capM; the site\'s code cannot go above it.', ['memory_cap' => $memoryCap]) }}</p>
                        @elseif ($key === 'post_max_size')
                            <p class="mt-1.5 text-[13px] text-muted">{{ __('Nginx also accepts requests up to this size for this site.') }}</p>
                        @endif
                    </div>
                @endforeach

                <label for="php-custom" class="font-medium md:pt-2">{{ __('Custom directives') }}</label>
                <div class="max-w-xl">
                    <textarea id="php-custom" wire:model="custom" rows="3" @disabled($readonly) placeholder="{{ __('session.cookie_secure = 1') }}" class="w-full rounded-md border border-line bg-surface px-2.5 py-2 font-mono text-[13px] disabled:opacity-60"></textarea>
                    @error('custom') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    <p class="mt-1.5 text-[13px] text-muted"><x-t text="One php.ini setting per line: :part. Isolation settings (open_basedir, disable_functions…) cannot be changed."><x-slot:part><span class="font-mono">{{ __('name = value') }}</span></x-slot:part></x-t></p>
                </div>

                @if ($customerSite && auth()->user()->is_admin)
                    <span class="font-medium">{{ __('Running commands') }}</span>
                    <label class="flex max-w-xl items-start gap-2.5">
                        <input type="checkbox" wire:model="allowFunctions" @disabled($busy) class="mt-0.5 size-4 accent-accent">
                        <span>{{ __('Let this site use functions such as exec, shell_exec and proc_open') }}<span class="mt-0.5 block text-[13px] text-muted">{{ __('These functions are off on customer sites. Turn them on only for sites you trust that need them.') }}</span></span>
                    </label>
                @endif
            </div>
        </div>

        <div class="border-t border-line">
            <h2 class="px-5 pt-4 text-[14.5px] font-semibold">{{ __('PHP-FPM pool') }}</h2>
            <div class="grid grid-cols-1 gap-x-6 gap-y-5 p-5 text-[13.5px] md:grid-cols-[220px_1fr]">
                <span class="font-medium md:pt-2" id="pm-label">{{ __('Worker management') }}</span>
                <div class="max-w-xl" role="radiogroup" aria-labelledby="pm-label">
                    <div class="grid gap-2">
                        @foreach (PhpVersions::PM as $key => [$label, $hint])
                            <label @class(['flex gap-3 rounded-lg border p-3', 'border-accent bg-accent-soft' => $pm === $key, 'border-line hover:bg-surface-2 cursor-pointer' => $pm !== $key && ! $readonly, 'border-line opacity-60' => $pm !== $key && $readonly])>
                                <input type="radio" wire:model.live="pm" value="{{ $key }}" @disabled($readonly) class="mt-0.5 size-4 accent-accent">
                                <span><span class="block font-medium">{{ $label }}</span><span class="mt-0.5 block text-[12.5px] text-muted">{{ $hint }}</span></span>
                            </label>
                        @endforeach
                    </div>
                    @error('pm') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>

                @foreach ([
                    'maxChildren' => [__('Most workers'), PhpVersions::DEFAULT_MAX_CHILDREN, __('PHP requests answered at once. Each worker may use up to the memory limit: :max_children_cap', ['max_children_cap' => ($maxChildrenCap < 1000 ? "; at most {$maxChildrenCap}." : '.')])],
                    'maxRequests' => [__('Worker renewal'), 500, __('A worker is renewed after this many requests; it prevents memory leaks.')],
                    'requestTimeout' => [__('Request timeout'), '', __('Seconds. A request running longer is ended; if empty, only the longest run time applies.')],
                ] as $field => [$label, $placeholder, $help])
                    <label for="pool-{{ $field }}" class="font-medium md:pt-2">{{ $label }}</label>
                    <div class="max-w-xl">
                        <input id="pool-{{ $field }}" type="text" inputmode="numeric" wire:model="{!! $field !!}" placeholder="{{ $placeholder }}" @disabled($readonly) class="{{ $input }} w-40">
                        @error($field) <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                        <p class="mt-1.5 text-[13px] text-muted">{{ $help }}</p>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-3 rounded-b-xl border-t border-line px-5 py-3">
            <button type="submit" wire:loading.attr="disabled" wire:target="save" @disabled($busy) class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">
                <x-icon name="loader-circle" class="animate-spin" wire:loading wire:target="save" />{{ __('Save') }}
            </button>
            <a href="{{ route('sites.show', $site) }}" wire:navigate class="grid h-9 place-items-center rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</a>
            <button type="button" wire:click="restartFpm" wire:loading.attr="disabled" wire:target="restartFpm" @disabled($busy) class="flex h-9 items-center gap-2 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2 disabled:opacity-40 sm:ml-auto">
                <x-icon name="rotate-ccw" wire:loading.class="animate-spin" wire:target="restartFpm" />{{ __('Restart PHP-FPM') }}
            </button>
            @if ($busy)
                <span class="text-[13px] text-muted">{{ __('The site is updating; you can change this when it is done.') }}</span>
            @endif
        </div>
    </form>
</div>
