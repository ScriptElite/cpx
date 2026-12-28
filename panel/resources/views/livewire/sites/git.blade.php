@php
    use App\Support\When;
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2 disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $dl = 'grid gap-1 py-3 sm:grid-cols-[11rem_1fr] sm:gap-4';
    $link = 'text-[13px] whitespace-nowrap text-accent hover:underline';
    $providerIcon = $repo ? (['github' => 'github', 'gitlab' => 'gitlab'][$repo->provider()] ?? 'git-branch') : 'git-branch';
@endphp
<div class="space-y-6">
    @if ($busy)
        <div wire:poll.3s hidden></div>
    @endif

    <div>
        <x-site-header :site="$site" active="overview" :tool="__('Git deployment')" />
        <h1 class="mt-6 text-[18px] font-semibold tracking-tight">{{ __('Git deployment') }}</h1>
        <p class="mt-1 text-[13px] text-muted">{{ __('Take the site\'s files from a Git repository: "Deploy" writes the branch\'s latest version into the folder, or on every push if you like. Every deploy can be put back.') }}</p>
    </div>

    @if ($site->laravelApp)
        <section class="rounded-xl border border-line bg-surface p-5 text-[13.5px]">
            <p class="font-medium">{{ __('This site has a Laravel application.') }}</p>
            <p class="mt-1 text-muted">{{ __('Laravel applications deploy as zero-downtime releases; the repository, webhook and history are there.') }}</p>
            <a href="{{ route('laravel.show', [$site->laravelApp, 'section' => 'deployments']) }}" wire:navigate class="{{ $btn }} mt-3 w-fit">{{ __('Laravel → Deploys') }}</a>
        </section>
    @elseif ($repo === null)
        {{-- 连接仓库 --}}
        <section class="rounded-xl border border-line bg-surface">
            <form wire:submit="connect">
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Connect repository') }}</h2>
                <div class="p-5 text-[13.5px]">
                    @include('livewire.sites.partials.git-form', ['picker' => $picker, 'hosts' => $hosts])
                </div>
                <div class="flex justify-end border-t border-line px-5 py-3">
                    <button type="submit" class="{{ $primary }}"><x-icon name="git-branch" />{{ __('Link') }}</button>
                </div>
            </form>
        </section>
    @else
        <section class="min-w-0 rounded-xl border border-line bg-surface">
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <button type="button" wire:click="deploy" @disabled($busy || $site->isSuspended()) class="{{ $primary }}">
                    <x-icon name="rocket" />{{ __('Deploy') }}
                </button>
                <button type="button" wire:click="openSettings" class="{{ $btn }}"><x-icon name="settings" />{{ __('Settings') }}</button>
                @if ($busy)
                    <span class="flex items-center gap-1.5 text-[13px] text-muted"><x-icon name="loader-circle" class="size-3.5 animate-spin" />{{ __('Deploy running') }}</span>
                @elseif ($site->isSuspended())
                    <span class="text-[13px] text-muted">{{ __('The site is suspended; it cannot be deployed.') }}</span>
                @endif
                <div class="relative ml-auto" x-data="{ open: false }">
                    <button type="button" @click="open = !open" class="grid size-9 place-items-center rounded-md text-muted hover:bg-surface-2 hover:text-fg" aria-label="{{ __('More actions') }}"><x-icon name="ellipsis-vertical" /></button>
                    <div x-show="open" x-cloak @click.outside="open = false" class="absolute top-full right-0 z-20 mt-1 w-56 rounded-lg border border-line bg-surface py-1 text-[13.5px] shadow-lg">
                        @if ($repo->usesKey())
                            <button type="button" wire:click="showKey" @click="open = false" class="w-full px-3 py-2 text-left hover:bg-surface-2">{{ __('Deploy key') }}</button>
                        @endif
                        <button type="button" wire:click="$set('disconnecting', true)" @click="open = false" @disabled($busy) class="w-full px-3 py-2 text-left text-crit hover:bg-surface-2 disabled:opacity-40">{{ __('Disconnect the repository') }}</button>
                    </div>
                </div>
            </div>

            <dl class="divide-y divide-line px-5 py-1 text-[13.5px]">
                <div class="{{ $dl }}">
                    <dt class="text-muted">{{ __('Repository') }}</dt>
                    <dd class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                        <x-icon :name="$providerIcon" />
                        <span class="font-mono break-all">{{ $repo->repositoryName() }}</span>
                        <span class="text-muted">· <x-t text="branch :branch → :path"><x-slot:branch><span class="font-mono text-fg">{{ $repo->branch }}</span></x-slot:branch><x-slot:path><span class="font-mono text-fg">{{ $repo->path }}</span></x-slot:path></x-t></span>
                        <span class="text-2xs text-muted">{{ $repo->usesKey() ? __('SSH, with the deploy key') : ($repo->token ? __('https, with an access token') : __('https, public')) }}@if ($repo->remote_repository) · {{ __('picked from a :provider account', ['provider' => $repo->providerLabel()]) }}@endif</span>
                    </dd>
                </div>
                <div class="{{ $dl }}">
                    <dt class="text-muted">{{ __('Live release') }}</dt>
                    <dd>
                        @if ($liveDeployment)
                            <span class="font-mono text-[13px] text-accent">{{ $liveDeployment->shortCommit() }}</span>
                            <span>{{ $liveDeployment->message }}</span>
                            <span class="text-[13px] text-muted">· #{{ $liveDeployment->number }} · {{ When::withTime($liveDeployment->finished_at ?? $liveDeployment->created_at) }}</span>
                        @else
                            <span class="text-muted">{{ __('Not deployed yet. "Deploy" puts the branch\'s latest version into :path.', ['path' => $repo->path]) }}</span>
                        @endif
                    </dd>
                </div>
                <div class="{{ $dl }}">
                    <dt class="text-muted">{{ __('Automatic deployment') }}</dt>
                    <dd class="min-w-0 space-y-1">
                        <label class="flex items-center gap-2.5">
                            <input type="checkbox" @checked($repo->auto_deploy) wire:change="setAutoDeploy($event.target.checked)" class="size-4 accent-[rgb(var(--accent))]">
                            <x-t text="Deploy on push to :branch"><x-slot:branch><span class="font-mono">{{ $repo->branch }}</span></x-slot:branch></x-t>
                        </label>
                        <p class="text-2xs text-muted" x-data="{ copied: false }">
                            <x-t text="Webhook: :url"><x-slot:url><span class="font-mono break-all">{{ $repo->webhookUrl() }}</span></x-slot:url></x-t>
                            <button type="button" @click="navigator.clipboard.writeText(@js($repo->webhookUrl())); copied = true; setTimeout(() => copied = false, 2000)" class="text-accent hover:underline"><span x-show="! copied">{{ __('Copy') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span></button>
                        </p>
                        @if ($repo->remote_hook_id)
                            <p class="text-2xs text-muted"><x-t text="Webhook added to the :provider repository. To deploy from CI, send an empty :part to the same address."><x-slot:provider>{{ $repo->providerLabel() }}</x-slot:provider><x-slot:part><span class="font-mono">POST</span></x-slot:part></x-t></p>
                        @else
                            <p class="text-2xs text-muted"><x-t text="Add the address to the repository's webhook settings (push event). To deploy from CI, send an empty :part to the same address."><x-slot:part><span class="font-mono">POST</span></x-slot:part></x-t></p>
                        @endif
                    </dd>
                </div>
                <div class="{{ $dl }}">
                    <dt class="text-muted">{{ __('Post-deploy commands') }}</dt>
                    <dd class="min-w-0">
                        @if ($repo->commands)
                            <pre class="max-h-24 overflow-auto font-mono text-[12.5px] whitespace-pre-wrap">{{ $repo->commands }}</pre>
                        @else
                            <span class="text-muted">{{ __('None') }}</span> <button type="button" wire:click="openSettings" class="{{ $link }}">{{ __('Add') }}</button>
                        @endif
                    </dd>
                </div>
            </dl>

            <div class="relative overflow-x-auto border-t border-line">
                <table class="w-full text-[13.5px] sm:min-w-[720px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Deployment') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Commit') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium md:table-cell">{{ __('Triggered by') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Duration') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Status') }}</th>
                            <th class="px-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($deployments as $d)
                            <tr wire:key="git-{{ $d->id }}" class="hover:bg-surface-2/60">
                                <td class="py-3 pr-3 pl-5 font-mono text-[13px] whitespace-nowrap">
                                    #{{ $d->number }}
                                    @if ($liveDeployment?->id === $d->id)<span class="ml-1 font-sans text-2xs text-accent">{{ __('live') }}</span>@endif
                                    <div class="font-sans text-2xs text-muted">{{ When::withTime($d->started_at ?? $d->created_at) }}</div>
                                    <x-status-badge :status="$d->status" class="mt-1 font-sans sm:hidden" />
                                </td>
                                <td class="max-w-0 px-3 py-3 sm:w-[40%]">
                                    @if ($d->kind === 'undo')
                                        <span class="text-muted">{{ __('First deploy undone; the earlier files were restored') }}</span>
                                    @else
                                        <span class="block truncate">
                                            @if ($d->shortCommit())<span class="font-mono text-[13px] text-accent">{{ $d->shortCommit() }}</span>@endif
                                            <span @class(['text-muted' => $d->message === null])>{{ $d->message ?? __('Deploy of :branch', ['branch' => $d->branch]) }}</span>
                                        </span>
                                        <span class="block text-2xs text-muted">
                                            @if ($d->kind === 'rollback'){{ __('return to an earlier version') }} · @endif
                                            @if ($d->changed_files !== null){{ trans_choice(':count file|:count files', $d->changed_files) }}@endif
                                            @if ($d->saved_files) · {{ __(':count existing files saved', ['count' => $d->saved_files]) }}@endif
                                        </span>
                                    @endif
                                </td>
                                <td class="hidden px-3 py-3 whitespace-nowrap md:table-cell">{{ $d->triggered_by ?? 'Cpx' }}</td>
                                <td class="num hidden px-3 py-3 whitespace-nowrap text-muted sm:table-cell">{{ $d->durationLabel() ?? '…' }}</td>
                                <td class="hidden px-3 py-3 sm:table-cell">
                                    <x-status-badge :status="$d->status" />
                                    @if ($d->error)<p class="mt-1 max-w-xs truncate text-2xs text-muted" title="{{ $d->error }}">{{ $d->error }}</p>@endif
                                </td>
                                <td class="px-3 py-3 text-right whitespace-nowrap">
                                    <div class="flex flex-col items-end gap-1.5 sm:block sm:space-x-3">
                                        <button type="button" wire:click="showLog({{ $d->id }})" class="{{ $link }}">{{ __('Log') }}</button>
                                        @if (! $busy && $d->kind !== 'undo' && $d->commit && $d->status->isLive() && $d->commit !== $repo->live_commit)
                                            <button type="button" wire:click="confirmRollback({{ $d->id }})" class="{{ $link }}">{{ __('Return to this release') }}</button>
                                        @endif
                                        @if (! $busy && $firstDeploy?->id === $d->id)
                                            <button type="button" wire:click="$set('undoing', true)" class="{{ $link }}">{{ __('Undo the first deploy') }}</button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-5 py-10 text-center">
                                    <p class="font-medium">{{ __('No deploys yet') }}</p>
                                    <p class="mt-1 text-[13px] text-muted">{{ __('On the first deploy, files of the same name in the target folder are saved; they come back if the first deploy is undone.') }}</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    {{-- 设置 --}}
    @if ($repo)
        <x-modal :title="__('Git deployment settings')" show="editing" size="max-w-2xl">
            <form wire:submit="saveSettings">
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Git deployment settings') }}</h2>
                <div class="p-5 text-[13.5px]">
                    @include('livewire.sites.partials.git-form', ['hasToken' => $repo->token !== null, 'hosts' => [], 'picker' => null])
                </div>
                <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('editing', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
                </div>
            </form>
        </x-modal>
    @endif

    {{-- 部署日志 --}}
    @if ($log)
        <div x-data @keydown.escape.window="$wire.closeLog()" class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4">
            <div class="w-full max-w-3xl min-w-0 rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Deployment log') }}">
                <h2 class="flex h-12 items-center gap-3 border-b border-line px-5 text-[14.5px] font-semibold">
                    {{ match ($log->kind) { 'rollback' => __('Return to release'), 'undo' => __('Undo of the first deploy'), default => __('Deployment') } }} #{{ $log->number }}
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
                <p class="p-5 text-[13.5px] text-muted">
                    <x-t text="The files of commit :commit are written to :path; files added since are removed. Your files that are not in the repository stay as they are." :with="['path' => $repo->path]"><x-slot:commit><span class="font-mono text-fg">{{ $rollbackTo->shortCommit() }}</span></x-slot:commit></x-t>
                    @if ($repo->commands) {{ __('The post-deploy commands run again.') }}@endif
                </p>
                <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('rollbackId', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="button" wire:click="rollback" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Return to release') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- 撤销首次部署 --}}
    @if ($repo && $firstDeploy)
        <x-modal :title="__('Undo the first deploy')" show="undoing">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Put the folder back as it was before Git?') }}</h2>
            <p class="p-5 text-[13.5px] text-muted">
                <x-t text="The files from the repository are removed from :path and the :count files the first deploy overwrote are restored. The repository stays connected; you can deploy again at any time." :with="['path' => $repo->path, 'count' => (int) $firstDeploy->saved_files]" />
            </p>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('undoing', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="undoFirst" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Undo') }}</button>
            </div>
        </x-modal>
    @endif

    {{-- 断开连接 --}}
    @if ($repo)
        <x-modal :title="__('Disconnect the repository')" show="disconnecting">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Disconnect the repository?') }}</h2>
            <p class="p-5 text-[13.5px] text-muted"><x-t text="The files stay in :path as they are. The repository copy on the server, the deploy key and the deploy history are deleted; earlier versions can no longer be put back." :with="['path' => $repo->path]" /></p>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('disconnecting', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="disconnect" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Disconnect') }}</button>
            </div>
        </x-modal>
    @endif

    {{-- 部署密钥 --}}
    <x-modal :title="__('Deploy key')" show="showingKey">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Deploy key') }}</h2>
        <div class="space-y-2 p-5 text-[13.5px]" x-data="{ copied: false }">
            @foreach ($linkErrors as $error)
                <p class="flex items-start gap-2 rounded-md bg-warn-soft px-3 py-2"><x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />{{ $error }}</p>
            @endforeach
            <p class="text-muted"><x-t text="The private repository is fetched with this key. Add the public key under :part in the repository as :part2, then press &quot;Deploy&quot;."><x-slot:part><span class="font-medium text-fg">{{ __('Deploy keys') }}</span></x-slot:part><x-slot:part2><span class="font-medium text-fg">{{ __('read-only') }}</span></x-slot:part2></x-t>@if ($repo?->deployKeysUrl()) <a href="{{ $repo->deployKeysUrl() }}" target="_blank" rel="noopener" class="text-accent hover:underline">{{ __('Open in :app', ['app' => $repo->providerLabel()]) }}</a>@endif</p>
            <pre class="rounded-md border border-line bg-surface-2 p-3 font-mono text-[12px] break-all whitespace-pre-wrap">{{ $publicKey }}</pre>
            <button type="button" @click="navigator.clipboard.writeText(@js($publicKey)); copied = true; setTimeout(() => copied = false, 2000)" class="h-8 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2"><span x-show="! copied">{{ __('Copy') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span></button>
        </div>
        <div class="flex justify-end border-t border-line px-5 py-3">
            <button type="button" wire:click="$set('showingKey', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
        </div>
    </x-modal>
</div>
