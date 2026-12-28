@php
    use App\Livewire\Laravel\LaravelIndex;
    use App\Support\When;
    $dl = 'grid gap-1 py-3 sm:grid-cols-[230px_1fr] sm:gap-6';
    $check = 'size-4 accent-[rgb(var(--accent))]';
    $link = 'text-[13px] whitespace-nowrap text-muted hover:text-fg';
    $providerIcon = ['github' => 'github', 'gitlab' => 'gitlab'][$app->provider()] ?? 'git-branch';
@endphp
<div>
    @if ($busy)
        <div wire:poll.3s hidden></div>
    @endif
    @if ($agentError)
        <p class="border-b border-line bg-crit-soft/40 px-5 py-2.5 text-[13px] text-crit">{{ $agentError }}</p>
    @endif

    <dl class="divide-y divide-line px-5 py-2 text-[13.5px]">
        <div class="{{ $dl }}">
            <dt class="text-muted">{{ __('Source') }}</dt>
            <dd class="flex flex-wrap items-center gap-2">
                @if ($app->repository)
                    <x-icon :name="$providerIcon" />
                    <span class="font-mono">{{ $app->repositoryName() }}</span>
                    <span class="text-muted">· {{ $app->providerLabel() }}@if ($app->branch) <x-t text="· branch :branch"><x-slot:branch><span class="font-mono">{{ $app->branch }}</span></x-slot:branch></x-t>@endif</span>
                    <button type="button" wire:click="showKey" class="text-[13px] text-accent hover:underline">{{ __('Deploy key') }}</button>
                    <button type="button" wire:click="openConnect" class="text-[13px] text-accent hover:underline">{{ __('Change') }}</button>
                @elseif ($app->isPackage())
                    <span class="text-muted">{{ __('Installed from a release package; the application updates itself from its own panel. Cpx does not deploy this application.') }}</span>
                @else
                    <span class="text-muted">{{ $app->source === 'create' ? __('No Git repository is connected; the app was set up as a new project.') : __('No Git repository is connected.') }}</span>
                    <button type="button" wire:click="openConnect" class="text-[13px] text-accent hover:underline">{{ __('Connect repository') }}</button>
                @endif
            </dd>
        </div>
        <div class="{{ $dl }}">
            <dt class="text-muted">{{ __('Automatic deployment') }}</dt>
            <dd class="space-y-1">
                <label class="flex items-center gap-2.5">
                    <input type="checkbox" @checked($app->auto_deploy) wire:change="setting('auto_deploy', $event.target.checked)" @disabled(! $app->repository) class="{{ $check }}">
                    <span>@if ($app->branch)<x-t text="Deploy on push to :branch"><x-slot:branch><span class="font-mono">{{ $app->branch }}</span></x-slot:branch></x-t>@else{{ __('deploy on push') }}@endif</span>
                </label>
                <p class="text-2xs text-muted" x-data="{ copied: false }">
                    <x-t text="Webhook: :app"><x-slot:app><span class="font-mono break-all">{{ $app->webhookUrl() }}</span></x-slot:app></x-t>
                    <button type="button" @click="navigator.clipboard.writeText(@js($app->webhookUrl())); copied = true; setTimeout(() => copied = false, 2000)" class="text-accent hover:underline"><span x-show="! copied">{{ __('Copy') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span></button>
                </p>
                @if ($app->remote_hook_id)
                    <p class="text-2xs text-muted"><x-t text="Webhook added to the :provider repository (push and pull request events). To deploy from CI, send an empty :part to the same address; :part2 picks a branch or tag."><x-slot:provider>{{ $app->providerLabel() }}</x-slot:provider><x-slot:part><span class="font-mono">POST</span></x-slot:part><x-slot:part2><span class="font-mono">?ref=v1.2.0</span></x-slot:part2></x-t></p>
                @else
                <p class="text-2xs text-muted"><x-t text="Add the address to the repository's webhook settings (push event). To deploy from CI, send an empty :part to the same address; :part2 picks the branch or tag."><x-slot:part><span class="font-mono">POST</span></x-slot:part><x-slot:part2><span class="font-mono">?ref=v1.2.0</span></x-slot:part2></x-t></p>
                @endif
            </dd>
        </div>
        <div class="{{ $dl }}">
            <dt class="text-muted">{{ __('Zero-downtime deployment') }}</dt>
            <dd class="flex flex-wrap items-center gap-x-2 gap-y-1">
                @if ($app->isManaged())
                    <span>{{ __('On') }} <span class="text-muted">· <x-t text="every release is installed under :releases, the :current link switches in one step · keep the last"><x-slot:releases><span class="font-mono">releases/</span></x-slot:releases><x-slot:current><span class="font-mono">current</span></x-slot:current></x-t></span></span>
                    <select wire:change="setting('keep_releases', $event.target.value)" aria-label="{{ __('Releases kept') }}" class="h-7 rounded-md border border-line bg-surface px-1.5 text-[13px]">
                        @foreach ([2, 3, 5, 10, 20] as $n)
                            <option value="{{ $n }}" @selected($app->keep_releases === $n)>{{ $n }}</option>
                        @endforeach
                    </select>
                    <span class="text-muted">{{ __('releases') }}</span>
                @else
                    <span class="text-muted"><x-t text="At the first deployment the application moves to the :releases layout; :env and :storage are copied from :path. Until then the application runs in place." :with="['path' => $app->path]"><x-slot:releases><span class="font-mono">laravel/releases/</span></x-slot:releases><x-slot:env><span class="font-mono">.env</span></x-slot:env><x-slot:storage><span class="font-mono">storage</span></x-slot:storage></x-t></span>
                @endif
            </dd>
        </div>
        <div class="{{ $dl }}">
            <dt class="text-muted">{{ __('Safety net') }}</dt>
            <dd class="space-y-1.5">
                <label class="flex items-center gap-2.5"><input type="checkbox" @checked($app->auto_rollback) wire:change="setting('auto_rollback', $event.target.checked)" class="{{ $check }}">{{ __('Roll back to the previous release automatically if the health check fails') }}</label>
                <label class="flex items-center gap-2.5"><input type="checkbox" @checked($app->backup_before_deploy) wire:change="setting('backup_before_deploy', $event.target.checked)" class="{{ $check }}">{{ __('Back up the database before every deployment') }}</label>
                <form wire:submit="saveHealthPath" class="flex flex-wrap items-center gap-2">
                    <span class="text-muted">{{ __('Health address') }}</span>
                    <input wire:model="healthPath" aria-label="{{ __('Health address') }}" class="h-8 w-40 rounded-md border bg-surface px-2.5 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('healthPath') ? 'border-crit' : 'border-line' }}">
                    <button type="submit" class="h-8 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2">{{ __('Save') }}</button>
                    @error('healthPath')<span class="text-[13px] text-crit">{{ $message }}</span>@enderror
                </form>
                <p class="text-2xs text-muted"><x-t text="After migrations this address is requested 3 times; if it answers with anything other than 2xx, the code goes back to the previous release. Database migrations are not rolled back; if needed, restore the pre-deploy backup from :backups. If the backup can't be taken, the deploy doesn't start."><x-slot:backups><button type="button" wire:click="$dispatch('show-section', { section: 'backups' })" class="text-accent hover:underline">{{ __('Backups') }}</button></x-slot:backups></x-t></p>
            </dd>
        </div>
    </dl>

    <div class="relative overflow-x-auto border-t border-line">
        <table class="w-full min-w-[720px] text-[13.5px]">
            <thead>
                <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                    <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Version') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Commit') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Triggered by') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Duration') }}</th>
                    <th class="px-3 py-2.5 font-medium">{{ __('Status') }}</th>
                    <th class="px-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @forelse ($deployments as $d)
                    <tr wire:key="dep-{{ $d->id }}" class="hover:bg-surface-2/60">
                        <td class="py-3 pr-3 pl-5 font-mono text-[13px] whitespace-nowrap">
                            #{{ $d->number }}
                            @if ($d->release === $app->current_release && $d->status->isLive() || ($d->kind === 'rollback' && $d->release === $app->current_release && $loop->first))<span class="ml-1 font-sans text-2xs text-accent">{{ __('live') }}</span>@endif
                            <div class="font-sans text-2xs text-muted">{{ When::withTime($d->started_at ?? $d->created_at) }}</div>
                        </td>
                        <td class="px-3 py-3">
                            @if ($d->kind === 'rollback')
                                <span class="text-muted">{{ __('return to release releases/:release', ['release' => $d->release]) }}</span>
                            @else
                                @if ($d->shortCommit())<span class="font-mono text-[13px] text-accent">{{ $d->shortCommit() }}</span>@endif
                                <span class="text-muted">{{ $d->message ?? ($d->kind === 'install' ? __('Installation') : ($d->ref ? __(':ref deployment', ['ref' => $d->ref]) : __('Deployment'))) }}</span>
                                @if ($d->ref)<div class="font-mono text-2xs text-muted">{{ $d->ref }}</div>@endif
                            @endif
                        </td>
                        <td class="px-3 py-3 whitespace-nowrap">{{ $d->triggered_by ?? 'Cpx' }}</td>
                        <td class="num px-3 py-3 whitespace-nowrap text-muted">{{ $d->durationLabel() ?? '…' }}</td>
                        <td class="px-3 py-3">
                            <x-status-badge :status="$d->status" />
                            @if ($d->error)<p class="mt-1 line-clamp-4 max-w-md text-2xs break-words text-muted" title="{{ $d->error }}">{{ $d->error }}</p>@endif
                        </td>
                        <td class="space-x-3 px-3 py-3 text-right whitespace-nowrap">
                            <button type="button" wire:click="showLog({{ $d->id }})" class="{{ $link }}">{{ __('Log') }}</button>
                            @if ($canReturn($d))
                                <button type="button" wire:click="confirmRollback({{ $d->id }})" class="{{ $link }}">{{ __('Return to this release') }}</button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-5 py-10 text-center text-muted">{{ __('No deployments yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <details class="border-t border-line px-5 py-4 text-[13px]" @if ($errors->has('hooks.*')) open @endif>
        <summary class="cursor-pointer text-accent">{{ __('Deployment steps and hooks') }}</summary>
        <form wire:submit="saveHooks" class="mt-3 space-y-3">
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                @foreach (['before_build' => [__('Before the build'), __('After the code is pulled and storage and .env are linked')], 'before_activate' => [__('Before going live'), __('Build and migrate are done, right before current switches')], 'after_activate' => [__('After going live'), __('current has switched; if it fails, it rolls back')]] as $key => [$title, $desc])
                    <label class="block">
                        <span class="font-medium">{{ $title }}</span> <span class="text-2xs text-muted">{{ $desc }}</span>
                        <textarea wire:model="hooks.{!! $key !!}" rows="5" spellcheck="false" placeholder="{{ __('# no commands') }}"
                                  class="mt-1.5 w-full rounded-md border border-line bg-surface-2 p-3 font-mono text-[12.5px] outline-none focus:border-accent"></textarea>
                    </label>
                @endforeach
            </div>
            <p class="text-2xs text-muted"><x-t text="At every deployment Cpx does these in order: pulls the code, links :part and :part2, :part3, the front-end build, :part4, :part5, the :part6 migration, reloads PHP-FPM and restarts the workers. Here you write only your own steps; the scripts run as the site's user in the release folder with :part7. No SSH needed."><x-slot:part><span class="font-mono">storage</span></x-slot:part><x-slot:part2><span class="font-mono">.env</span></x-slot:part2><x-slot:part3><span class="font-mono">composer install --no-dev</span></x-slot:part3><x-slot:part4><span class="font-mono">migrate --force</span></x-slot:part4><x-slot:part5><span class="font-mono">optimize</span></x-slot:part5><x-slot:part6><span class="font-mono">current</span></x-slot:part6><x-slot:part7><span class="font-mono">bash</span></x-slot:part7></x-t></p>
            <button type="submit" class="h-8 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2">{{ __('Save steps') }}</button>
        </form>
    </details>

    {{-- 部署日志 --}}
    @if ($log)
        <div x-data @keydown.escape.window="$wire.closeLog()" class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4">
            <div class="w-full max-w-3xl min-w-0 rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Deployment log') }}">
                <h2 class="flex h-12 items-center gap-3 border-b border-line px-5 text-[14.5px] font-semibold">
                    {{ $log->kind === 'rollback' ? __('Return to release') : __('Deployment') }} #{{ $log->number }}
                    <x-status-badge :status="$log->status" />
                </h2>
                <div class="p-5">
                    <x-run-log :run="$log->run" class="h-96" />
                </div>
                <div class="flex justify-end border-t border-line px-5 py-3">
                    <button type="button" wire:click="closeLog" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- 回退到此版本 --}}
    @if ($rollbackTo)
        <div x-data @keydown.escape.window="$wire.set('rollbackId', null)" class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4">
            <div class="w-full max-w-lg rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Return to release') }}">
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Return to release #:number?', ['number' => $rollbackTo->number]) }}</h2>
                <p class="p-5 text-[13.5px] text-muted">{{ __('The code returns to this release, PHP-FPM reloads and the queue workers restart. There is no downtime. Database migrations are not rolled back.') }}</p>
                <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('rollbackId', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="button" wire:click="rollback" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Return to release') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- 部署密钥 --}}
    <x-modal :title="__('Deploy key')" show="showingKey">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Deploy key') }}</h2>
        <div class="space-y-2 p-5 text-[13.5px]" x-data="{ copied: false }">
            @foreach ($linkErrors as $error)
                <p class="flex items-start gap-2 rounded-md bg-warn-soft px-3 py-2"><x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />{{ $error }}</p>
            @endforeach
            <p class="text-muted"><x-t text="Private repositories are pulled with this key. Add the public key to the repository's :part section as :part2."><x-slot:part><span class="font-medium text-fg">{{ __('Deploy keys') }}</span></x-slot:part><x-slot:part2><span class="font-medium text-fg">{{ __('read-only') }}</span></x-slot:part2></x-t>@if ($app->deployKeysUrl()) <a href="{{ $app->deployKeysUrl() }}" target="_blank" rel="noopener" class="text-accent hover:underline">{{ __('Open in :app', ['app' => $app->providerLabel()]) }}</a>@endif</p>
            <pre class="rounded-md border border-line bg-surface-2 p-3 font-mono text-[12px] break-all whitespace-pre-wrap">{{ $publicKey }}</pre>
            <button type="button" @click="navigator.clipboard.writeText(@js($publicKey)); copied = true; setTimeout(() => copied = false, 2000)" class="h-8 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2"><span x-show="! copied">{{ __('Copy') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span></button>
            @if ($app->repository && str_starts_with($app->repository, 'https://'))
                <p class="text-2xs text-muted"><x-t text="The repository is currently pulled with :part; if it is private, choose &quot;Private repository&quot; with &quot;Change&quot;."><x-slot:part><span class="font-mono">https://</span></x-slot:part></x-t></p>
            @endif
        </div>
        <div class="flex justify-end border-t border-line px-5 py-3">
            <button type="button" wire:click="$set('showingKey', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
        </div>
    </x-modal>

    {{-- 连接仓库 --}}
    <x-modal :title="__('Connect repository')" show="connecting">
        <form wire:submit="connect">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Connect a Git repository') }}</h2>
            <div class="space-y-3 p-5 text-[13.5px]">
                <div class="flex flex-wrap gap-2">
                    @foreach (LaravelIndex::PROVIDERS as $key => [$label])
                        <label class="flex h-8 cursor-pointer items-center gap-2 rounded-md border border-line px-3 text-[13px] has-[:checked]:border-accent has-[:checked]:bg-accent-soft/40"><input type="radio" wire:model.live="provider" value="{{ $key }}" class="{{ $check }}">{{ $label }}</label>
                    @endforeach
                </div>
                @if ($picker)
                    @include('livewire.partials.git-picker')
                    <button type="button" wire:click="$set('typeAddress', true)" class="text-[13px] text-accent hover:underline">{{ __('Type the repository address') }}</button>
                @else
                    <input wire:model="repository" aria-label="{{ __('Repository') }}" placeholder="{{ __('user/repository or repository address') }}" autocomplete="off" spellcheck="false"
                           class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('repository') ? 'border-crit' : 'border-line' }}">
                    @error('repository')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                        <input wire:model="branch" aria-label="{{ __('Branch') }}" placeholder="{{ __('main') }}" class="h-9 w-40 rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('branch') ? 'border-crit' : 'border-line' }}">
                        <label class="flex items-center gap-2.5"><input type="checkbox" wire:model="private" class="{{ $check }}">{{ __('Private repository (with a deploy key)') }}</label>
                    </div>
                    @error('branch')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
                    @if ($typeAddress && isset($hosts[$provider]))
                        <button type="button" wire:click="$set('typeAddress', false)" class="text-[13px] text-accent hover:underline">{{ __('Pick from the :provider list', ['provider' => $hosts[$provider]]) }}</button>
                    @endif
                @endif
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('connecting', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Link') }}</button>
            </div>
        </form>
    </x-modal>
</div>
