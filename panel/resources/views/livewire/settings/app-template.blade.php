@php
    use App\Enums\DeploymentStatus;
    use App\Enums\LaravelAppStatus;
    use App\Models\AppTemplate;
    use App\Services\Laravel\AppTemplates;
    use App\Services\Laravel\LaravelApps;
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $sel = 'h-9 rounded-md border border-line bg-surface px-2.5 text-[13px] outline-none focus:border-accent';
    $area = 'w-full rounded-md border bg-surface px-3 py-2 font-mono text-[12.5px] leading-5 outline-none focus:border-accent';
    $row = 'grid items-start gap-2 py-3.5 sm:grid-cols-[200px_1fr] sm:gap-6';
    $chip = 'flex h-8 cursor-pointer items-center gap-2 rounded-md border border-line px-3 text-[13px] has-[:checked]:border-accent has-[:checked]:bg-accent-soft/40';
    $check = 'size-4 accent-[rgb(var(--accent))]';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2';
    $primary = 'h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $secondary = 'h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2';
    $icons = ['github' => 'github', 'gitlab' => 'gitlab', 'bitbucket' => 'git-branch', 'other' => 'link'];
    $package = $template->isPackage();
    $code = fn (string $s) => '<span class="font-mono text-fg">'.e($s).'</span>';
    $badge = fn (string $tone, string $text) => '<span class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2 py-0.5 text-2xs font-medium '.['ok' => 'bg-ok-soft text-ok', 'warn' => 'bg-warn-soft text-warn', 'crit' => 'bg-crit-soft text-crit', 'muted' => 'bg-surface-2 text-muted'][$tone].'"><i class="size-1.5 rounded-full '.['ok' => 'bg-ok', 'warn' => 'bg-warn', 'crit' => 'bg-crit', 'muted' => 'bg-muted'][$tone].'"></i>'.e($text).'</span>';
@endphp
<div class="space-y-6">
    @if ($busy)
        <div wire:poll.5s hidden></div>
    @endif
    <div>
        <nav class="flex items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
            <a href="{{ route('settings.general') }}" wire:navigate class="hover:text-accent">{{ __('Settings') }}</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <a href="{{ route('settings.templates') }}" wire:navigate class="hover:text-accent">{{ __('Application templates') }}</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <span class="text-fg">{{ $template->name }}</span>
        </nav>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
            <h1 class="text-[22px] font-semibold tracking-tight">{{ $template->name }}</h1>
            <div class="flex gap-2">
                <button type="button" wire:click="check" wire:loading.attr="disabled" wire:target="check" class="{{ $btn }}"><x-icon name="refresh-cw" />{{ __('Check version') }}</button>
                <button type="button" wire:click="export" title="{{ __('The file includes the values in the .env template; the Git account and linked sites are not included.') }}" class="{{ $btn }}"><x-icon name="download" />{{ __('Export') }}</button>
            </div>
        </div>
        <p class="mt-1 flex flex-wrap items-center gap-x-2 text-[13px] text-muted">
            <span class="flex items-center gap-1.5"><x-icon :name="$icons[$template->provider] ?? 'link'" class="size-3.5" />@if ($template->webUrl())<a href="{{ $template->webUrl() }}" target="_blank" rel="noopener" class="font-mono hover:text-accent">{{ $template->repositoryLabel() }}</a>@else<span class="font-mono">{{ $template->repositoryLabel() }}</span>@endif</span>
            <span>·</span>
            @if ($package)
                <span>@if ($template->latest_version){{ __('release package') }} <span class="font-mono text-fg">{{ $template->latest_version }}</span>@else{{ __('release package, latest version') }}@endif</span>
            @elseif ($template->ref_type === 'tag')
                <span>{{ __('tag') }} <span class="font-mono text-fg">{{ $template->ref }}</span></span>
            @else
                <span>{{ __('branch') }} <span class="font-mono text-fg">{{ $template->ref }}</span> @if ($template->latest_commit)<span class="font-mono">{{ substr($template->latest_commit, 0, 7) }}</span>@endif</span>
            @endif
            <span>·</span><span>{{ trans_choice(':count site|:count sites', $template->apps()->count()) }}</span>
        </p>
        @if ($template->check_error)
            <p class="mt-2 flex items-start gap-2 rounded-md bg-crit-soft px-3 py-2 text-[13px]"><x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-crit" /><span>{{ __('Could not read the version: :reason', ['reason' => $template->check_error]) }}</span></p>
        @endif
    </div>

    <div class="grid items-start gap-6 md:grid-cols-[200px_minmax(0,1fr)]">
        <x-settings-nav current="settings.templates" />
        <div class="min-w-0 space-y-6">
            <section class="min-w-0 rounded-xl border border-line bg-surface">
                <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
                    @foreach (['general' => __('General'), 'env' => __('Environment (.env)'), 'setup' => __('Setup steps'), 'sites' => __('Sites')] as $key => $label)
                        <button type="button" wire:click="show('{{ $key }}')" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                                @class(['-mb-px flex h-12 items-center gap-1.5 border-b-2 whitespace-nowrap', 'border-accent font-medium text-fg' => $tab === $key, 'border-transparent text-muted hover:text-fg' => $tab !== $key])>
                            {{ $label }}
                            @if ($key === 'sites' && $behind->count() > 0)<span class="num rounded-full bg-warn-soft px-1.5 text-2xs leading-5 font-semibold text-warn">{{ $behind->count() }}</span>@endif
                        </button>
                    @endforeach
                </div>

                @if ($tab === 'general')
                    <form wire:submit="saveGeneral" class="max-w-3xl px-5 py-2 text-[13.5px]">
                        <div class="divide-y divide-line">
                            <div class="{{ $row }}">
                                <label for="t-name" class="sm:pt-2">{{ __('Name') }}</label>
                                <div>
                                    <input id="t-name" wire:model="name" maxlength="60" class="{{ $field }} sm:w-80 {{ $errors->has('name') ? 'border-crit' : 'border-line' }}">
                                    @error('name')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1.5 text-2xs text-muted">{{ __('This name and description appear in the list when installing.') }}</p>@enderror
                                </div>
                            </div>
                            <div class="{{ $row }}">
                                <label for="t-desc" class="sm:pt-2">{{ __('Description') }}</label>
                                <div><input id="t-desc" wire:model="description" maxlength="300" class="{{ $field }} border-line"></div>
                            </div>
                            <div class="{{ $row }}">
                                <span class="sm:pt-2">{{ $package ? __('Release package') : __('Git repository') }}</span>
                                <div class="space-y-2">
                                    <p class="pt-2 font-mono">{{ $template->repositoryLabel() }}</p>
                                    @if ($template->provider !== 'other' && ($accounts->isNotEmpty() || $template->git_account_id))
                                        <div class="flex flex-wrap items-center gap-2">
                                            <label for="t-account" class="text-muted">{{ __('Git account') }}</label>
                                            <select id="t-account" wire:model="gitAccountId" class="{{ $sel }}">
                                                <option value="">{{ __('None (public repository)') }}</option>
                                                @foreach ($accounts as $a)
                                                    <option value="{{ $a->id }}">{{ $a->username }} ({{ AppTemplate::PROVIDERS[$a->provider] }})</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    @endif
                                    <p class="text-2xs text-muted">
                                        @if ($package)
                                            {{ __('Each install downloads the latest published package, unpacks it into the site\'s app/ folder and sets the site root to app/public. The application does later updates from its own panel; Cpx stays out of it.') }}
                                        @elseif ($template->private)
                                            {{ __('Private repository. On each install Cpx generates a separate read-only deploy key for that site and adds it to the repository through this account. The key is removed when the application is removed.') }}
                                        @else
                                            {{ __('Public repository; fetched from its address.') }}
                                        @endif
                                    </p>
                                </div>
                            </div>
                            <div class="{{ $row }}">
                                <span class="sm:pt-1.5">{{ $package && $template->package_url ? __('Package address') : __('Version') }}</span>
                                <div class="space-y-2">
                                    @if ($package)
                                        @if ($template->package_url)
                                            <input wire:model="packageUrl" aria-label="{{ __('Package address') }}" spellcheck="false" class="{{ $field }} font-mono {{ $errors->has('packageUrl') ? 'border-crit' : 'border-line' }}">
                                            @error('packageUrl')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
                                        @else
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="text-muted">{{ __('File attached to the latest release') }}</span>
                                                <input wire:model="packageAsset" aria-label="{{ __('Package file') }}" spellcheck="false" class="h-9 w-56 rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('packageAsset') ? 'border-crit' : 'border-line' }}">
                                            </div>
                                            @error('packageAsset')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
                                            @if ($template->latest_package)
                                                <p class="text-2xs text-muted"><x-t text="Current: :file (:size)"><x-slot:file><span class="font-mono text-fg">{{ $template->latest_package['name'] ?? '' }}</span></x-slot:file><x-slot:size>{{ number_format(($template->latest_package['size'] ?? 0) / 1048576, 1) }} MB</x-slot:size></x-t></p>
                                            @endif
                                        @endif
                                        <p class="text-2xs text-muted">{{ __('New installs always get the latest package. The Sites tab shows each site\'s own version.') }}</p>
                                    @else
                                        <div class="flex flex-wrap items-center gap-2">
                                            <label class="{{ $chip }}"><input type="radio" wire:model.live="refType" value="branch" class="{{ $check }}">{{ __('Branch') }}</label>
                                            <label class="{{ $chip }}"><input type="radio" wire:model.live="refType" value="tag" class="{{ $check }}">{{ __('Tag') }}</label>
                                            <input wire:model="ref" list="t-refs" aria-label="{{ $refType === 'tag' ? __('Tag') : __('Branch') }}" spellcheck="false" class="h-9 w-48 rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('ref') ? 'border-crit' : 'border-line' }}">
                                            <datalist id="t-refs">
                                                @foreach (array_slice($refs, 0, 100) as $r)
                                                    <option value="{{ $r }}"></option>
                                                @endforeach
                                            </datalist>
                                        </div>
                                        @error('ref')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
                                        <p class="text-2xs text-muted">{{ __('New installs use this version. When you change it, linked sites show "Update available"; no site changes until you update it. If you pick a branch, every new commit on it counts as a new version.') }}</p>
                                    @endif
                                </div>
                            </div>
                            <div class="{{ $row }}">
                                <label for="t-php" class="sm:pt-2">{{ __('PHP version') }}</label>
                                <div>
                                    <select id="t-php" wire:model="phpVersion" class="{{ $sel }} w-44">
                                        <option value="">{{ __('Site\'s version') }}</option>
                                        @foreach (array_unique(array_filter([...$phpVersions, $phpVersion])) as $v)
                                            <option value="{{ $v }}">{{ $v }}</option>
                                        @endforeach
                                    </select>
                                    <p class="mt-1.5 text-2xs text-muted">{{ __('The site is switched to this PHP version on install.') }}</p>
                                </div>
                            </div>
                            <div class="{{ $row }}">
                                <span class="sm:pt-1.5">{{ __('Database') }}</span>
                                <div class="space-y-2">
                                    <div class="flex flex-wrap gap-2">
                                        @foreach (AppTemplate::DATABASES as $key => $label)
                                            <label class="{{ $chip }}"><input type="radio" wire:model.live="database" value="{!! e($key) !!}" class="{{ $check }}">{{ __($label) }}</label>
                                        @endforeach
                                    </div>
                                    @if (in_array($database, ['mysql', 'postgresql'], true) && ! in_array($database, $dbServers, true))
                                        <p class="text-[13px] text-warn">{{ __('This database server is not installed; installs will fail. Install it in Software Management.') }}</p>
                                    @endif
                                    <p class="text-2xs text-muted">
                                        @if (in_array($database, ['mysql', 'postgresql'], true))
                                            <x-t text="Each site gets its own database and user: :name. It counts towards the database limit of the customer's package."><x-slot:name><span class="font-mono">&lt;{{ __('account') }}&gt;_{{ $template->databaseSuffix() }}</span></x-slot:name></x-t>
                                        @elseif ($database === 'sqlite')
                                            {{ __('An SQLite file next to the application; kept between versions.') }}
                                        @else
                                            {{ __('No database is created.') }}
                                        @endif
                                        <x-t text="Used in setup commands as :values."><x-slot:values><span class="font-mono">{db.name}</span>, <span class="font-mono">{db.user}</span>, <span class="font-mono">{db.password}</span></x-slot:values></x-t>
                                    </p>
                                </div>
                            </div>
                            <div class="{{ $row }}">
                                <span class="sm:pt-0.5">{{ $package ? __('Processes') : __('Build and processes') }}</span>
                                <div class="space-y-1.5">
                                    @unless ($package)
                                        <label class="flex flex-wrap items-center gap-2.5"><input type="checkbox" wire:model="frontend" class="{{ $check }}">{{ __('Build the front end') }}
                                            <select wire:model="packageManager" aria-label="{{ __('Package manager') }}" class="h-7 rounded-md border border-line bg-surface px-2 font-mono text-[12.5px]">
                                                @foreach (LaravelApps::PACKAGE_MANAGERS as $pm)
                                                    <option value="{{ $pm }}">{{ $pm }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                    @endunless
                                    <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="worker" class="{{ $check }}">{{ __('Run a queue worker') }} <span class="text-muted">{{ __('(1 worker)') }}</span></label>
                                    <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="scheduler" class="{{ $check }}">{{ __('Run the scheduler') }} <span class="font-mono text-muted">schedule:run</span></label>
                                </div>
                            </div>
                            @unless ($package)
                                <div class="{{ $row }}">
                                    <span class="sm:pt-0.5">{{ __('When updating') }}</span>
                                    <div class="space-y-1.5">
                                        <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="updateMaintenance" class="{{ $check }}">{{ __('Show visitors a maintenance page') }}</label>
                                        <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="updateBackup" class="{{ $check }}">{{ __('Back up the database first') }}</label>
                                        <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="updateRollback" class="{{ $check }}">{{ __('Roll back automatically if the site does not come up') }}</label>
                                    </div>
                                </div>
                            @endunless
                            <div class="{{ $row }}">
                                <span class="sm:pt-1.5">{{ __('Who can install') }}</span>
                                <div class="space-y-1.5">
                                    <label class="flex items-center gap-2.5"><input type="radio" name="t-who" @checked(! $customersCanInstall) wire:click="$set('customersCanInstall', false)" class="{{ $check }}">{{ __('Administrators only') }}</label>
                                    <label class="flex items-center gap-2.5"><input type="radio" name="t-who" @checked($customersCanInstall) wire:click="$set('customersCanInstall', true)" class="{{ $check }}">{{ __('Customers can install it on their own sites too') }}</label>
                                    <p class="text-2xs text-muted">{{ __('Customers only see the template\'s name and description; the repository, .env template and commands are not shown to them.') }}</p>
                                </div>
                            </div>
                            <details class="py-3.5" @if ($errors->has('healthPath') || $errors->has('versionFile')) open @endif>
                                <summary class="cursor-pointer text-muted hover:text-fg">{{ __('Advanced') }}</summary>
                                <div class="mt-3 grid items-start gap-x-6 gap-y-3 sm:grid-cols-[200px_1fr]">
                                    <label for="t-health" class="sm:pt-2">{{ __('Health address') }}</label>
                                    <div>
                                        <input id="t-health" wire:model="healthPath" class="{{ $sel }} w-48 font-mono {{ $errors->has('healthPath') ? 'border-crit' : '' }}">
                                        @error('healthPath')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
                                    </div>
                                    @if ($package)
                                        <label for="t-version" class="sm:pt-2">{{ __('Version file') }}</label>
                                        <div>
                                            <input id="t-version" wire:model="versionFile" class="{{ $sel }} w-48 font-mono {{ $errors->has('versionFile') ? 'border-crit' : '' }}">
                                            @error('versionFile')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1 text-2xs text-muted">{{ __('Sites\' versions are read from this file of the application.') }}</p>@enderror
                                        </div>
                                    @endif
                                </div>
                            </details>
                        </div>
                        <div class="flex flex-wrap items-center gap-2 border-t border-line py-4">
                            <button type="submit" wire:loading.attr="disabled" wire:target="saveGeneral" class="{{ $primary }}">{{ __('Save') }}</button>
                            <button type="button" wire:click="revert" class="{{ $secondary }}">{{ __('Cancel') }}</button>
                            <button type="button" wire:click="$set('deleting', true)" class="ml-auto text-[13px] text-crit hover:underline">{{ __('Delete template') }}</button>
                        </div>
                    </form>
                @elseif ($tab === 'env')
                    <form wire:submit="saveEnv" class="space-y-5 px-5 py-5 text-[13.5px]">
                        <div class="grid items-start gap-2 sm:grid-cols-[200px_1fr] sm:gap-6">
                            <label for="t-env" class="sm:pt-1">{{ __('.env template') }}</label>
                            <div class="min-w-0 space-y-2">
                                <textarea id="t-env" wire:model="envTemplate" rows="9" spellcheck="false" placeholder="MAIL_FROM_ADDRESS=&quot;info@{site.domain}&quot;" class="{{ $area }} {{ $errors->has('envTemplate') ? 'border-crit' : 'border-line' }}"></textarea>
                                @error('envTemplate')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
                                <p class="text-2xs text-muted">
                                    @if ($package)
                                        {{ __('Optional. If left empty, the application\'s install command writes the .env file. If filled in, .env.example is taken and Cpx\'s values and these lines are written over it.') }}
                                    @else
                                        <x-t text="On install the application's :file is taken and these lines are written over it."><x-slot:file><span class="font-mono">.env.example</span></x-slot:file></x-t>
                                    @endif
                                    {{ __('Available values:') }}
                                    {!! collect(AppTemplates::PLACEHOLDERS)->map(fn ($p) => $code($p))->implode(', ') !!}.
                                </p>
                                <p class="flex items-start gap-2 rounded-md bg-surface-2 px-3 py-2 text-2xs text-muted"><x-icon name="info" class="mt-px size-3.5 shrink-0" /><span><x-t text="Cpx writes these itself, you do not need them in the template: :keys. Updates do not touch the :env file."><x-slot:keys>{!! $code('APP_KEY') !!}, {!! $code('APP_URL') !!}, {!! $code('APP_ENV=production') !!}, {!! $code('APP_DEBUG=false') !!}, {!! $code('DB_*') !!}</x-slot:keys><x-slot:env><span class="font-mono">.env</span></x-slot:env></x-t></span></p>
                            </div>
                        </div>
                        <div class="grid items-start gap-2 sm:grid-cols-[200px_1fr] sm:gap-6">
                            <span class="sm:pt-1">{{ __('Install questions') }}</span>
                            <div class="min-w-0 rounded-lg border border-line">
                                @if ($fields === [])
                                    <p class="px-4 py-3 text-[13px] text-muted"><x-t text="No questions. Add one and use its answer as :ask."><x-slot:ask><span class="font-mono">{ask.ANAHTAR}</span></x-slot:ask></x-t></p>
                                @else
                                    <div class="overflow-x-auto">
                                        <table class="w-full min-w-[520px] text-[13px]">
                                            <thead>
                                                <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                                                    <th class="py-2 pr-3 pl-4 font-medium">{{ __('Key') }}</th>
                                                    <th class="px-3 py-2 font-medium">{{ __('Question') }}</th>
                                                    <th class="px-3 py-2 font-medium">{{ __('Default') }}</th>
                                                    <th class="py-2 pr-4 pl-3"></th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-line">
                                                @foreach ($fields as $i => $f)
                                                    <tr wire:key="field-{{ $f['key'] }}">
                                                        <td class="py-2.5 pr-3 pl-4 font-mono">{{ $f['key'] }}</td>
                                                        <td class="px-3 py-2.5">{{ $f['label'] }} <span class="text-2xs text-muted">· {{ collect([$f['type'] === 'file' ? __('file') : null, $f['required'] ? __('required') : __('optional'), $f['secret'] ? __('secret') : null])->filter()->implode(', ') }}</span></td>
                                                        <td class="px-3 py-2.5 font-mono text-muted">{{ $f['default'] !== '' ? $f['default'] : '—' }}</td>
                                                        <td class="py-2.5 pr-4 pl-3 text-right whitespace-nowrap"><button type="button" wire:click="editField({{ $i }})" class="text-[13px] text-accent hover:underline">{{ __('Edit') }}</button></td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                                <div class="border-t border-line px-4 py-2.5"><button type="button" wire:click="editField(-1)" class="flex items-center gap-1.5 text-[13px] text-accent hover:underline"><x-icon name="plus" class="size-3.5" />{{ __('Add question') }}</button></div>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-2 border-t border-line pt-4 sm:pl-[224px]">
                            <button type="submit" wire:loading.attr="disabled" wire:target="saveEnv" class="{{ $primary }}">{{ __('Save') }}</button>
                            <button type="button" wire:click="revert" class="{{ $secondary }}">{{ __('Cancel') }}</button>
                        </div>
                    </form>
                @elseif ($tab === 'setup')
                    <form wire:submit="saveSetup" class="max-w-3xl px-5 py-2 text-[13.5px]">
                        <div class="divide-y divide-line">
                            <div class="{{ $row }}">
                                <label for="t-setup" class="sm:pt-1">{{ __('After the first install') }}</label>
                                <div>
                                    <textarea id="t-setup" wire:model="setupCommands" rows="4" spellcheck="false" placeholder="{{ $package ? 'php artisan app:install --no-interaction --url={site.url} --db-database={db.name} --db-username={db.user} --db-password={db.password}' : 'php artisan storage:link' }}" class="{{ $area }} {{ $errors->has('setupCommands') ? 'border-crit' : 'border-line' }}"></textarea>
                                    @error('setupCommands')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
                                    <p class="mt-1.5 text-2xs text-muted"><x-t text="Only on install, once. One command per line (:a, :b or :c); they run in order as the site's user. If one fails, the rest do not run; output appears in the install log. Placeholders are the same as in the .env template."><x-slot:a><span class="font-mono">php artisan</span></x-slot:a><x-slot:b><span class="font-mono">composer</span></x-slot:b><x-slot:c><span class="font-mono">npm</span></x-slot:c></x-t>
                                        @if ($package) {{ __('Enter the application\'s own install command here.') }} @endif</p>
                                </div>
                            </div>
                            <div class="{{ $row }}">
                                <span class="sm:pt-0.5">{{ __('First administrator account') }}</span>
                                <div class="space-y-2">
                                    <label class="flex items-center gap-2.5"><input type="checkbox" wire:model.live="createAdmin" class="{{ $check }}">{{ __('Create an administrator account on install') }}</label>
                                    @if ($createAdmin)
                                        <input wire:model="adminCommand" aria-label="{{ __('Administrator command') }}" spellcheck="false" placeholder="php artisan app:create-admin --name={admin.name} --email={admin.email} --password={admin.password}" class="{{ $field }} font-mono text-[12.5px] {{ $errors->has('adminCommand') ? 'border-crit' : 'border-line' }}">
                                        @error('adminCommand')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
                                        <p class="text-2xs text-muted"><x-t text="The install form asks for a name and e-mail. Cpx generates the password and shows it once to whoever started the install; it is hidden in the log and deleted when the install finishes. The command runs after the setup steps. If your setup command creates the administrator itself, leave this off and use :values there."><x-slot:values><span class="font-mono">{admin.*}</span></x-slot:values></x-t></p>
                                    @else
                                        <p class="text-2xs text-muted"><x-t text="When off, setup commands can still use :values; the form then does not ask for an administrator."><x-slot:values><span class="font-mono">{admin.*}</span></x-slot:values></x-t></p>
                                    @endif
                                </div>
                            </div>
                            @if ($package)
                                <div class="{{ $row }}">
                                    <span class="sm:pt-0.5">{{ __('Updates') }}</span>
                                    <p class="text-[13px] text-muted">{{ __('This application updates itself from its own panel; Cpx does not install later versions. The queue worker and scheduler stay in Cpx.') }}</p>
                                </div>
                            @else
                                <div class="{{ $row }}">
                                    <span class="sm:pt-0.5">{{ __('On every update') }}</span>
                                    <div class="space-y-3">
                                        <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="migrate" class="{{ $check }}">{{ __('Run database migrations') }} <span class="font-mono text-muted">migrate --force</span></label>
                                        <div>
                                            <p class="mb-1 text-2xs text-muted">{{ __('Before the new release goes live (bash script)') }}</p>
                                            <textarea wire:model="beforeActivate" rows="2" spellcheck="false" class="{{ $area }} border-line"></textarea>
                                        </div>
                                        <div>
                                            <p class="mb-1 text-2xs text-muted">{{ __('After the new release goes live (bash script)') }}</p>
                                            <textarea wire:model="afterActivate" rows="2" spellcheck="false" placeholder="php artisan cache:clear" class="{{ $area }} border-line"></textarea>
                                        </div>
                                        <p class="text-2xs text-muted">{{ __('These are written to each site\'s Deployments → Deploy steps and taken again from the template on every update.') }}</p>
                                    </div>
                                </div>
                            @endif
                        </div>
                        <div class="flex gap-2 border-t border-line py-4">
                            <button type="submit" wire:loading.attr="disabled" wire:target="saveSetup" class="{{ $primary }}">{{ __('Save') }}</button>
                            <button type="button" wire:click="revert" class="{{ $secondary }}">{{ __('Cancel') }}</button>
                        </div>
                    </form>
                @else
                    <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                        @if ($package)
                            <button type="button" wire:click="check" wire:loading.attr="disabled" wire:target="check" class="{{ $btn }}"><x-icon name="refresh-cw" />{{ __('Refresh versions') }}</button>
                        @elseif ($behind->count() > 0)
                            <button type="button" wire:click="$set('confirmingAll', true)" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110"><x-icon name="rocket" />{{ __("Update all to :version (:count)", ['version' => $template->versionLabel(), 'count' => $behind->count()]) }}</button>
                        @endif
                        <button type="button" wire:click="openInstall" class="{{ $btn }}"><x-icon name="plus" />{{ __('Install on a site') }}</button>
                        <label class="relative ml-auto w-full sm:w-56">
                            <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
                            <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search sites') }}" aria-label="{{ __('Search sites') }}" class="h-9 w-full rounded-md border border-transparent bg-surface-2 pr-3 pl-9 text-[13.5px] outline-none focus:border-accent focus:bg-surface">
                        </label>
                    </div>
                    @if ($apps->isEmpty())
                        <p class="px-5 py-8 text-center text-[13.5px] text-muted">{{ $search !== '' ? __('No matching site.') : __('This template is not installed on any site yet.') }}</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[720px] text-[13.5px]">
                                <thead>
                                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                                        <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Site') }}</th>
                                        <th class="px-3 py-2.5 font-medium">{{ __('Customer') }}</th>
                                        <th class="px-3 py-2.5 font-medium">{{ __('Version') }}</th>
                                        <th class="px-3 py-2.5 font-medium">{{ __('Status') }}</th>
                                        <th class="py-2.5 pr-5 pl-3"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-line">
                                    @foreach ($apps as $a)
                                        @php
                                            $d = $a->latestDeployment;
                                            $isBehind = $template->isBehind($a);
                                            $running = $a->status->isBusy() || $d?->status->isBusy();
                                        @endphp
                                        <tr class="hover:bg-surface-2/60" wire:key="app-{{ $a->id }}">
                                            <td class="py-3 pr-3 pl-5"><a href="{{ route('laravel.show', $a) }}" wire:navigate class="font-mono text-[13px] font-medium hover:text-accent">{{ $a->site->domain }}</a></td>
                                            <td class="px-3 py-3 whitespace-nowrap">{{ $a->site->customer()?->displayName() ?? '—' }}</td>
                                            <td class="px-3 py-3 font-mono whitespace-nowrap">{{ $a->template_version ?? '—' }}</td>
                                            <td class="px-3 py-3">
                                                @if ($running)
                                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-info-soft px-2 py-0.5 text-2xs font-medium whitespace-nowrap text-info"><x-icon name="loader-circle" class="size-3 animate-spin" />{{ $a->status === LaravelAppStatus::Installing ? __('Installing') : __('Updating') }}</span>
                                                @elseif ($a->status === LaravelAppStatus::Failed)
                                                    {!! $badge('crit', __('Installation failed')) !!}
                                                @elseif ($d && in_array($d->status, [DeploymentStatus::Failed, DeploymentStatus::RolledBack], true) && $d->kind === 'deploy')
                                                    {!! $badge('crit', $d->status === DeploymentStatus::RolledBack ? __(':version failed · rolled back', ['version' => $d->ref]) : __('Last update failed')) !!}
                                                @elseif ($d && $d->status === DeploymentStatus::Unhealthy)
                                                    {!! $badge('warn', __('Problem')) !!}
                                                @elseif ($isBehind)
                                                    {!! $badge('warn', $package ? __('New version available') : __('Update available')) !!}
                                                @elseif ($a->template_version === null)
                                                    {!! $badge('muted', __('Version unknown')) !!}
                                                @else
                                                    {!! $badge('ok', __('Up to date')) !!}
                                                @endif
                                            </td>
                                            <td class="py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                                @if (! $package && $isBehind && ! $running && $a->status === LaravelAppStatus::Active)
                                                    <button type="button" wire:click="updateApp({{ $a->id }})" class="text-[13px] text-accent hover:underline">{{ __('Update') }}</button>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if ($package && $behind->count() > 0)
                            <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('Applications installed from a release package update from their own panels; Cpx only shows their versions.') }}</p>
                        @endif
                    @endif
                @endif
            </section>
        </div>
    </div>

    {{-- 添加问题 / 编辑 --}}
    <x-modal :title="__('Install question')" show="fieldIndex !== null" close="$wire.fieldIndex = null">
        <form wire:submit="saveField">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ ($fieldIndex ?? -1) >= 0 ? __('Edit question') : __('Add question') }}</h2>
            <div class="grid grid-cols-1 gap-x-4 gap-y-3 p-5 text-[13.5px] sm:grid-cols-[8rem_minmax(0,1fr)]">
                <label for="f-key" class="sm:pt-2">{{ __('Key') }}</label>
                <div>
                    <input id="f-key" wire:model="fieldForm.key" spellcheck="false" placeholder="STORE_NAME" class="{{ $field }} font-mono uppercase {{ $errors->has('fieldForm.key') ? 'border-crit' : 'border-line' }}">
                    @error('fieldForm.key')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1 text-2xs text-muted"><x-t text="The answer is used as :ask."><x-slot:ask><span class="font-mono">{ask.{{ $fieldForm['key'] ?: 'ANAHTAR' }}}</span></x-slot:ask></x-t></p>@enderror
                </div>
                <label for="f-label" class="sm:pt-2">{{ __('Question') }}</label>
                <div>
                    <input id="f-label" wire:model="fieldForm.label" maxlength="80" placeholder="{{ __('Store name') }}" class="{{ $field }} {{ $errors->has('fieldForm.label') ? 'border-crit' : 'border-line' }}">
                    @error('fieldForm.label')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
                </div>
                <span class="sm:pt-1.5">{{ __('Type') }}</span>
                <div class="flex flex-wrap gap-2">
                    <label class="{{ $chip }}"><input type="radio" wire:model.live="fieldForm.type" value="text" class="{{ $check }}">{{ __('Text') }}</label>
                    <label class="{{ $chip }}"><input type="radio" wire:model.live="fieldForm.type" value="file" class="{{ $check }}">{{ __('File') }}</label>
                </div>
                @if ($fieldForm['type'] === 'text')
                    <label for="f-default" class="sm:pt-2">{{ __('Default') }}</label>
                    <div>
                        <input id="f-default" wire:model="fieldForm.default" spellcheck="false" placeholder="{customer.name}" class="{{ $field }} font-mono border-line">
                        <p class="mt-1 text-2xs text-muted"><x-t text="Pre-filled in the form; :values can be used."><x-slot:values><span class="font-mono">{site.domain}</span>, <span class="font-mono">{customer.name}</span>, <span class="font-mono">{customer.email}</span></x-slot:values></x-t></p>
                    </div>
                @else
                    <span></span>
                    <p class="text-2xs text-muted"><x-t text="At most 256 KB. Written to the application's :dir folder; use its path with :file (a licence file, for example)."><x-slot:dir><span class="font-mono">storage/app/cpx/</span></x-slot:dir><x-slot:file><span class="font-mono">{file.{{ $fieldForm['key'] ?: 'ANAHTAR' }}}</span></x-slot:file></x-t></p>
                @endif
                <span></span>
                <div class="space-y-1.5">
                    <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="fieldForm.required" class="{{ $check }}">{{ __('Required') }}</label>
                    @if ($fieldForm['type'] === 'text')
                        <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="fieldForm.secret" class="{{ $check }}">{{ __('Secret') }} <span class="text-2xs text-muted">{{ __('· password field, hidden in the log') }}</span></label>
                    @endif
                </div>
            </div>
            <div class="flex items-center gap-2 border-t border-line px-5 py-3">
                @if (($fieldIndex ?? -1) >= 0)
                    <button type="button" wire:click="removeField({{ $fieldIndex }})" class="text-[13px] text-crit hover:underline">{{ __('Remove') }}</button>
                @endif
                <span class="ml-auto flex gap-2">
                    <button type="button" wire:click="$set('fieldIndex', null)" class="{{ $secondary }}">{{ __('Cancel') }}</button>
                    <button type="submit" class="{{ $primary }}">{{ __('Save') }}</button>
                </span>
            </div>
        </form>
    </x-modal>

    {{-- 批量更新 --}}
    <x-modal :title="__('Update sites')" show="confirmingAll">
        <div>
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ trans_choice('Update :count site to :version|Update :count sites to :version', $behind->count(), ['version' => $template->versionLabel()]) }}</h2>
            <div class="space-y-3 p-5 text-[13.5px]">
                <p><x-t text="Sites are updated :order, one at a time. On each site:"><x-slot:order><b class="font-medium">{{ __('in turn') }}</b></x-slot:order></x-t></p>
                <ol class="list-decimal space-y-1 pl-5 text-[13px]">
                    @if ($template->update_backup)<li>{{ __('the database is backed up,') }}</li>@endif
                    @if ($template->update_maintenance)<li>{{ __('visitors see a maintenance page,') }}</li>@endif
                    <li>{{ __('the new version is installed') }}@if ($template->migrate), <span class="font-mono">migrate --force</span>@endif {{ __('and the update steps run,') }}</li>
                    <li>{{ $template->update_rollback ? __('if the site comes up, maintenance is lifted; if not, the previous version is restored.') : __('then maintenance is lifted.') }}</li>
                </ol>
                <label class="flex items-start gap-2.5 rounded-md bg-surface-2 px-3 py-2"><input type="checkbox" wire:model="stopOnFailure" class="mt-0.5 {{ $check }}"><span>{{ __('If a site fails, do not update the rest') }} <span class="block text-2xs text-muted">{{ __('A broken version does not reach every customer.') }}</span></span></label>
                <p class="font-mono text-[12.5px] break-words text-muted">{{ $template->apps()->with('site')->get()->filter(fn ($a) => $template->isBehind($a))->map(fn ($a) => $a->site->domain)->sort()->implode(' · ') }}</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('confirmingAll', false)" class="{{ $secondary }}">{{ __('Cancel') }}</button>
                <button type="button" wire:click="updateAll" wire:loading.attr="disabled" class="{{ $primary }}">{{ __('Start update') }}</button>
            </div>
        </div>
    </x-modal>

    {{-- 安装到站点 --}}
    <x-modal :title="__('Install on a site')" show="installing" size="max-w-lg">
        <form wire:submit="install" class="flex max-h-[calc(100vh-2rem)] flex-col">
            <h2 class="flex h-12 shrink-0 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Install :name', ['name' => $template->name]) }}</h2>
            <div class="space-y-4 overflow-y-auto p-5 text-[13.5px]">
                <div>
                    <label for="t-site" class="mb-1.5 block">{{ __('Site') }}</label>
                    @if ($sites->isEmpty())
                        <p class="text-muted"><x-t text="No free site to install on. You can pick an Application :link."><x-slot:link><a href="{{ route('sites.index') }}" wire:navigate class="text-accent hover:underline">{{ __('when adding a site') }}</a></x-slot:link></x-t></p>
                    @else
                        <select id="t-site" wire:model.live="siteId" class="{{ $field }} font-mono {{ $errors->has('siteId') ? 'border-crit' : 'border-line' }}">
                            @foreach ($sites as $s)
                                <option value="{{ $s->id }}">{{ $s->domain }}</option>
                            @endforeach
                        </select>
                        @error('siteId')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1 text-2xs text-muted">{{ __('Active sites without a Laravel application. Existing files on the site are not touched.') }}</p>@enderror
                    @endif
                </div>
                @if ($picked && $sites->isNotEmpty())
                    @include('livewire.partials.template-form', ['template' => $picked, 'summary' => $summary])
                @endif
            </div>
            <div class="flex shrink-0 justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('installing', false)" class="{{ $secondary }}">{{ __('Cancel') }}</button>
                <button type="submit" @disabled($sites->isEmpty()) wire:loading.attr="disabled" wire:target="install" class="{{ $primary }}">{{ __('Install') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 删除模板 --}}
    <x-modal :title="__('Delete template')" show="deleting">
        <div>
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Delete ":name"?', ['name' => $template->name]) }}</h2>
            <div class="space-y-2 p-5 text-[13.5px]">
                <p>{{ __('Applications installed from the template are not deleted and keep running; they are only unlinked from the template and can no longer be updated from it.') }}</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('deleting', false)" class="{{ $secondary }}">{{ __('Cancel') }}</button>
                <button type="button" wire:click="delete" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit hover:brightness-110">{{ __('Delete template') }}</button>
            </div>
        </div>
    </x-modal>
</div>
