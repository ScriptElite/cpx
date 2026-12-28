@php
    use App\Enums\LaravelAppStatus;
    $check = 'size-4 accent-[rgb(var(--accent))]';
    $installing = $app->status !== LaravelAppStatus::Active && $install !== null && $app->current_release === null;
    $operate = auth()->user()->canOnApp($app, 'operate');
    $manage = auth()->user()->canOnApp($app, 'manage');
@endphp
<div class="space-y-6">
    {{-- 代理安装或移除应用期间持续刷新。 --}}
    @if ($app->status->isBusy())
        <div wire:poll.3s="refreshStatus" hidden></div>
    @endif

    {{-- 标题 --}}
    <div>
        <nav class="flex items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
            <a href="{{ route('laravel.index') }}" wire:navigate class="flex items-center gap-1 hover:text-accent"><x-icon name="arrow-left" class="size-3.5" />Laravel</a>
            <x-icon name="chevron-right" class="size-3.5" />
            @if ($app->previewOf)
                <a href="{{ route('laravel.show', ['app' => $app->previewOf->id, 'section' => 'previews']) }}" wire:navigate class="font-mono hover:text-accent">{{ $app->previewOf->site->domain }}</a>
                <x-icon name="chevron-right" class="size-3.5" />
            @endif
            <span class="font-mono text-fg">{{ $site->domain }}</span>
        </nav>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
            <div class="flex min-w-0 items-center gap-3">
                <h1 class="truncate font-mono text-[22px] font-semibold tracking-tight">{{ $site->domain }}</h1>
                <x-status-badge :status="$app->status" />
                @if ($app->previewOf)<span class="rounded-full bg-surface-2 px-2 py-0.5 text-2xs font-medium text-muted">{{ __('Preview') }}</span>@endif
                @if ($manage || auth()->user()->is_admin)
                <div class="relative" x-data="{ open: false }">
                    <button type="button" @click="open = !open" class="grid size-8 place-items-center rounded-md text-muted hover:bg-surface-2 hover:text-fg" aria-label="{{ __('More actions') }}"><x-icon name="ellipsis-vertical" /></button>
                    <div x-show="open" x-cloak @click.outside="open = false" class="absolute top-full left-0 z-20 mt-1 w-56 rounded-lg border border-line bg-surface py-1 text-[13.5px] shadow-lg">
                        @if (auth()->user()->canSeeSite($site))<a href="{{ route('sites.show', $site) }}" wire:navigate class="block px-3 py-2 hover:bg-surface-2">{{ __('Go to the site') }}</a>@endif
                        <button type="button" wire:click="openRemove" @click="open = false" @disabled($app->status->isBusy())
                                class="w-full px-3 py-2 text-left text-crit hover:bg-surface-2 disabled:opacity-40">{{ $app->previewOf ? __('Delete preview') : __('Remove application') }}</button>
                    </div>
                </div>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('laravel.index') }}" wire:navigate class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2"><x-icon name="arrow-left" />{{ __('Back to the list') }}</a>
                @if (! $installing && $operate)
                    <button type="button" wire:click="show('commands')" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2"><x-icon name="terminal" />{{ __('Run command') }}</button>
                    @unless ($app->isPackage())
                    <button type="button" wire:click="openDeploy" @disabled(! $app->canDeploy())
                            title="{{ $app->repository === null ? __('To deploy, first connect a Git repository in the Deployments section.') : ($running ? __('A deployment is running.') : '') }}"
                            class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">
                        @if ($running)<x-icon name="loader-circle" class="animate-spin" />{{ __('Deploying') }} @else<x-icon name="rocket" />{{ __('Deploy') }} @endif
                    </button>
                    @endunless
                @endif
            </div>
        </div>
        <p class="mt-1 text-[13px] text-muted">
            @if ($app->template)
                <x-t text="Template :template"><x-slot:template>@if (auth()->user()->isFullAdmin())<a href="{{ route('settings.templates.show', $app->template) }}" wire:navigate class="text-accent hover:underline">{{ $app->template->name }}</a>@else{{ $app->template->name }}@endif</x-slot:template></x-t>@if ($app->template_version) <span class="font-mono text-fg">{{ $app->template_version }}</span>@endif ·
            @endif
            @if ($app->isPackage())
                <x-t text="Release package, updates itself · :path"><x-slot:path><span class="font-mono">{{ $app->path }}</span></x-slot:path></x-t>
            @elseif ($app->previewOf)
                <x-t text="Preview of the :domain application · branch :branch"><x-slot:domain><span class="font-mono">{{ $app->previewOf->site->domain }}</span></x-slot:domain><x-slot:branch><span class="font-mono">{{ $app->branch }}</span></x-slot:branch></x-t>
            @elseif ($app->repository)
                <x-t text="Repository :app · branch :branch"><x-slot:app><span class="font-mono">{{ $app->repositoryName() }}</span></x-slot:app><x-slot:branch><span class="font-mono">{{ $app->branch ?? __('default') }}</span></x-slot:branch></x-t>
            @elseif ($app->source === 'existing')
                <x-t text="Application found on the site · :path"><x-slot:path><span class="font-mono">{{ $app->path }}</span></x-slot:path></x-t>
            @else
                <x-t text="New project · :package"><x-slot:package><span class="font-mono">{{ $app->package }}</span></x-slot:package></x-t>
            @endif
            @if ($app->laravel_version) · Laravel <span class="font-mono">{{ $app->laravel_version }}</span>@endif
            · PHP <span class="font-mono">{{ $site->php_version }}</span> · <span class="font-mono">{{ $site->systemUser->name }}</span>
        </p>
    </div>

    @if ($app->status === LaravelAppStatus::Removing)
        <div class="relative flex items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-info"></span>
            <x-icon name="loader-circle" class="animate-spin text-info" />
            <p><x-t text="Removing the application: stopping the queue workers and the scheduler, returning the site to the :part folder."><x-slot:part><span class="font-mono">public_html</span></x-slot:part></x-t></p>
        </div>
    @elseif ($app->status === LaravelAppStatus::Failed && ! $installing)
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-crit"></span>
            <x-icon name="triangle-alert" class="text-crit" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('The last operation could not be applied on the server.') }}</p>
                <p class="mt-0.5 font-mono text-[12.5px] break-words text-muted">{{ $app->last_error }}</p>
            </div>
        </div>
    @endif

    @if ($installing)
        {{-- 安装进行中或失败 --}}
        <section class="min-w-0 rounded-xl border border-line bg-surface">
            <div class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3">
                <h2 class="font-semibold">{{ $app->status === LaravelAppStatus::Failed ? __('Installation failed') : __('Installing') }}</h2>
                <x-status-badge :status="$install->status" />
                @if ($app->status === LaravelAppStatus::Failed && $operate)
                    <span class="ml-auto flex gap-2">
                        <button type="button" wire:click="retryInstall" class="flex h-8 items-center gap-2 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2"><x-icon name="refresh-cw" class="size-3.5" />{{ __('Try again') }}</button>
                        <button type="button" wire:click="openRemove" class="h-8 rounded-md border border-line px-3 text-[13px] text-crit hover:bg-surface-2">{{ __('Remove') }}</button>
                    </span>
                @endif
            </div>
            <div class="space-y-3 p-5 text-[13.5px]">
                @if ($app->status === LaravelAppStatus::Failed)
                    <p class="font-mono text-[12.5px] break-words text-crit">{{ $app->last_error }}</p>
                    <p class="text-[13px] text-muted">{{ __('The site stayed live as before. Look at the log and fix the problem, then press "Try again".') }}</p>
                @else
                    <p class="text-[13px] text-muted">{{ __('The code is being downloaded, dependencies installed and the application prepared. Installation continues even if you leave the page; when it is done the site serves the new application.') }}</p>
                @endif
                <x-run-log :run="$install->run" class="h-96" />
            </div>
        </section>
    @else
        <section class="grid min-w-0 grid-cols-1 rounded-xl border border-line bg-surface md:grid-cols-[210px_1fr]">
            <nav class="scroll-thin flex gap-0.5 overflow-x-auto overflow-y-hidden border-b border-line p-2 text-[13.5px] md:flex-col md:border-r md:border-b-0" aria-label="{{ __('Application sections') }}">
                @foreach ($sections as $group => $items)
                    <p class="mb-1 hidden px-3 text-2xs font-medium tracking-[.08em] text-muted uppercase md:block {{ $loop->first ? 'mt-1' : 'mt-3' }}">{{ $group }}</p>
                    @foreach ($items as $key => [$label])
                        <button type="button" wire:click="show(@js($key))" @if ($section === $key) aria-current="page" @endif
                                class="h-9 shrink-0 rounded-md px-3 text-left whitespace-nowrap {{ $section === $key ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:bg-surface-2 hover:text-fg' }}">{{ $label }}</button>
                    @endforeach
                @endforeach
            </nav>
            <div class="min-w-0">
                @livewire($component, ['appId' => $app->id], key($section.'-'.$app->id))
            </div>
        </section>
    @endif

    {{-- 部署 --}}
    <x-modal :title="__('Deploy')" show="deploying" size="max-w-md">
        <form wire:submit="deploy">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Deploy') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <div>
                    <label for="dep-ref" class="mb-1.5 block">{{ __('Branch or tag') }}</label>
                    <input id="dep-ref" wire:model="ref" placeholder="{{ $app->branch ?? __('default branch') }}" spellcheck="false" autocomplete="off"
                           class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('ref') ? 'border-crit' : 'border-line' }}">
                    @error('ref')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1 text-2xs text-muted">{{ __('If left empty, the repository\'s default branch is deployed.') }}</p>@enderror
                </div>
                <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="migrate" class="{{ $check }}"><span>{{ __('Run database migrations') }} (<span class="font-mono text-[13px]">migrate --force</span>)</span></label>
                <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="frontend" class="{{ $check }}"><span>{{ __('Build the front end') }} (<span class="font-mono text-[13px]">{{ $app->package_manager ?? 'npm' }} run build</span>)</span></label>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('deploying', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="deploy" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Deploy') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 移除 --}}
    <x-modal :title="__('Remove application')" show="removing">
        <form wire:submit="remove">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $app->previewOf ? __('Delete preview') : __('Remove the Laravel application') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                @if ($app->previewOf)
                <p class="text-muted">{{ __('The preview site, its files, SQLite database, certificate and DNS record are deleted. The main application is not affected.') }}</p>
                @else
                <p class="text-muted"><x-t text="The queue workers and scheduler stop, and the site serves the :part folder again. The site, domain and email stay in place."><x-slot:part><span class="font-mono">public_html</span></x-slot:part></x-t></p>
                @if ($app->isManaged())
                    <label class="flex items-start gap-2.5"><input type="checkbox" wire:model="removeFiles" class="mt-0.5 {{ $check }}"><span><x-t text="Also delete the code, the :env file and the :storage folder (:dir)"><x-slot:env><span class="font-mono">.env</span></x-slot:env><x-slot:storage><span class="font-mono">storage</span></x-slot:storage><x-slot:dir><span class="font-mono">laravel/</span></x-slot:dir></x-t></span></label>
                @else
                    <p class="text-muted"><x-t text="The application's files (:path) are not deleted."><x-slot:path><span class="font-mono">{{ $app->path }}</span></x-slot:path></x-t></p>
                @endif
                @endif
                <div>
                    <label for="rm-domain" class="mb-1.5 block"><x-t text="Type :domain to confirm"><x-slot:domain><span class="font-mono font-medium">{{ $site->domain }}</span></x-slot:domain></x-t></label>
                    <input id="rm-domain" wire:model="confirmDomain" autocomplete="off" spellcheck="false"
                           class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('confirmDomain') ? 'border-crit' : 'border-line' }}">
                    @error('confirmDomain')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('removing', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit hover:brightness-110">{{ __('Remove') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 应用模板的首个管理员，仅显示一次 --}}
    @if ($adminShown)
        <x-modal :title="__(':template administrator account', ['template' => $adminShown['template']])" show="adminShown" close="null">
            <div>
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __(':template administrator account', ['template' => $adminShown['template']]) }}</h2>
                <div class="space-y-3 p-5 text-[13.5px]">
                    <p><x-t text="This account is created when the install finishes. The password is shown :now; Cpx does not keep it after the install. Pass it to your customer or note it down."><x-slot:now><b class="font-medium">{{ __('only now') }}</b></x-slot:now></x-t></p>
                    <dl class="grid grid-cols-[110px_minmax(0,1fr)] gap-x-3 gap-y-2 rounded-md border border-line bg-surface-2 p-3">
                        <dt class="text-muted">{{ __('Name') }}</dt><dd class="break-words">{{ $adminShown['name'] }}</dd>
                        <dt class="text-muted">{{ __('Email') }}</dt><dd class="font-mono break-all">{{ $adminShown['email'] }}</dd>
                        <dt class="text-muted">{{ __('Password') }}</dt><dd class="font-mono break-all">{{ $adminShown['password'] }}</dd>
                    </dl>
                    <button type="button" x-data="{ copied: false }" @click="navigator.clipboard.writeText(@js(__('Name').': '.$adminShown['name']."\n".__('Email').': '.$adminShown['email']."\n".__('Password').': '.$adminShown['password'])); copied = true; setTimeout(() => copied = false, 2000)"
                            class="h-8 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2"><span x-show="! copied">{{ __('Copy details') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span></button>
                </div>
                <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                    <button type="button" wire:click="dismissAdmin" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('I noted it, close') }}</button>
                </div>
            </div>
        </x-modal>
    @endif
</div>
