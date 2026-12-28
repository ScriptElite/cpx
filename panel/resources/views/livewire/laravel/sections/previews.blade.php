@php
    use App\Livewire\Laravel\Sections\Previews;
    $dl = 'grid gap-1 py-3 sm:grid-cols-[230px_1fr] sm:gap-6';
    $check = 'size-4 accent-[rgb(var(--accent))]';
    $link = 'text-[13px] whitespace-nowrap text-muted hover:text-fg';
    $domain = $app->site->domain;
    $scheme = $app->site->hasHttps() ? 'https' : 'http';
@endphp
<div>
    @if ($busy)
        <div wire:poll.3s hidden></div>
    @endif
    @if ($agentError)
        <p class="border-b border-line bg-crit-soft/40 px-5 py-2.5 text-[13px] text-crit">{{ $agentError }}</p>
    @endif

    @unless ($available)
        <div class="px-5 py-10 text-center text-[13.5px]">
            <p class="font-medium">{{ __('Previews need a Git repository') }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('Preview environments install a branch of the repository on a separate subdomain. First connect and deploy a repository in the Deployments section.') }}</p>
        </div>
    @else
        <dl class="divide-y divide-line px-5 py-2 text-[13.5px]">
            <div class="{{ $dl }}">
                <dt class="text-muted">{{ __('Pull request previews') }}</dt>
                <dd class="space-y-1">
                    <label class="flex items-center gap-2.5"><input type="checkbox" @checked($app->previews_enabled) wire:change="setting('previews_enabled', $event.target.checked)" @disabled(! $operate) class="{{ $check }}">{{ __('Set up a preview when a pull request opens, delete it when it closes') }}</label>
                    <p class="text-2xs text-muted"><x-t text="For :app, also turn on pull request events for the webhook address in the Deployments section (GitHub: :part, GitLab: :part2) and set the webhook's secret (:secret) to the key at the end of the address; unsigned pull request events are not used. Pull requests from forks are not set up." :with="['app' => $app->providerLabel()]"><x-slot:part><span class="font-mono">Pull requests</span></x-slot:part><x-slot:part2><span class="font-mono">Merge request events</span></x-slot:part2><x-slot:secret><span class="font-mono">Secret</span></x-slot:secret></x-t></p>
                </dd>
            </div>
            <div class="{{ $dl }}">
                <dt class="text-muted">{{ __('Address') }}</dt>
                <dd><span class="font-mono text-[13px]">pr-{{ __('{number}') }}.{{ $domain }}</span> <span class="text-muted">{{ __('or for ones opened by hand') }}</span> <span class="font-mono text-[13px]">{{ __('{branch}') }}.{{ $domain }}</span>
                    <p class="mt-1 text-2xs text-muted"><x-t text="If the domain's DNS is on this server, the record and Let's Encrypt certificate come automatically; if it is elsewhere, point the :domain record to this server there."><x-slot:domain><span class="font-mono">*.{{ $domain }}</span></x-slot:domain></x-t></p>
                </dd>
            </div>
            <div class="{{ $dl }}">
                <dt class="text-muted">{{ __('Database') }}</dt>
                <dd class="space-y-1">
                    <p>{{ __('An empty SQLite database for each preview; migrations run during setup.') }}</p>
                    <label class="flex items-center gap-2.5"><input type="checkbox" @checked($app->preview_seed) wire:change="setting('preview_seed', $event.target.checked)" @disabled(! $operate) class="{{ $check }}"><x-t text="Run :part after setup"><x-slot:part><span class="font-mono text-[13px]">db:seed</span></x-slot:part></x-t></label>
                </dd>
            </div>
            <form wire:submit="saveSettings" class="{{ $dl }}">
                <dt class="text-muted sm:pt-1">.env</dt>
                <dd class="max-w-xl space-y-2">
                    <p class="text-[13px]"><x-t text="The app's .env file is copied; queue, mail, cache and session stay inside the preview only (:keys), and a new :part is generated."><x-slot:keys><span class="font-mono text-2xs">{{ implode(', ', array_diff($fixed, ['APP_KEY'])) }}</span></x-slot:keys><x-slot:part><span class="font-mono text-2xs">APP_KEY</span></x-slot:part></x-t></p>
                    <textarea wire:model="envText" rows="3" aria-label="{{ __('Preview-only .env values') }}" spellcheck="false" @disabled(! $operate) placeholder="STRIPE_KEY=pk_test_…&#10;FEATURE_NEW_CHECKOUT=true"
                              class="w-full rounded-md border bg-surface px-3 py-2 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('envText') ? 'border-crit' : 'border-line' }}"></textarea>
                    @error('envText')<p class="text-[13px] text-crit">{{ $message }}</p>@else<p class="text-2xs text-muted">{{ __('Values only for previews; written last, they override the ones above.') }}</p>@enderror
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-muted">{{ __('At most') }}</span>
                        <input type="number" min="1" max="20" wire:model="limit" aria-label="{{ __('Preview limit') }}" @disabled(! $operate) class="num h-8 w-20 rounded-md border bg-surface px-2.5 outline-none focus:border-accent {{ $errors->has('limit') ? 'border-crit' : 'border-line' }}">
                        <span class="text-muted">{{ __('previews') }}</span>
                        @if ($operate)<button type="submit" class="ml-auto h-8 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2">{{ __('Save') }}</button>@endif
                    </div>
                    @error('limit')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
                </dd>
            </form>
        </dl>

        <div class="flex flex-wrap items-center gap-2 border-t border-line px-5 py-3">
            <p class="text-2xs font-medium tracking-[.06em] text-muted uppercase">{{ __('Previews · :previews / :preview_limit', ['previews' => $previews->where('status', '!=', 'deleting')->count(), 'preview_limit' => $app->preview_limit]) }}</p>
            @if ($operate)
                <button type="button" wire:click="openCreate" class="ml-auto flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2"><x-icon name="plus" />{{ __('Open a branch preview') }}</button>
            @endif
        </div>
        <div class="relative overflow-x-auto border-t border-line">
            <table class="w-full min-w-[680px] text-[13.5px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Pull request / branch') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Address') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Status') }}</th>
                        <th class="px-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @forelse ($previews as $p)
                        @php $address = ($p->previewApp?->site->hasHttps() ? 'https' : 'http').'://'.$p->domain(); @endphp
                        <tr wire:key="pv-{{ $p->id }}" class="hover:bg-surface-2/60">
                            <td class="py-3 pr-3 pl-5">
                                @if ($p->pr_number)
                                    <span class="font-mono text-[13px]">#{{ $p->pr_number }}</span>
                                    @if ($p->pr_url)<a href="{{ $p->pr_url }}" target="_blank" rel="noopener" class="hover:text-accent">{{ $p->pr_title ?: __('Pull request') }}</a>@else{{ $p->pr_title }}@endif
                                @endif
                                <div class="font-mono text-2xs text-muted">{{ $p->branch }}@if ($p->created_by) <span class="font-sans">· {{ $p->created_by }}</span>@endif</div>
                            </td>
                            <td class="px-3 py-3 whitespace-nowrap"><a href="{{ $address }}" target="_blank" rel="noopener" class="font-mono text-[13px] text-accent hover:underline">{{ $p->domain() }}</a></td>
                            <td class="px-3 py-3"><x-status-badge :status="Previews::state($p)" />@if ($p->error)<div class="mt-0.5 max-w-xs text-2xs break-words text-crit">{{ $p->error }}</div>@endif</td>
                            <td class="space-x-3 px-3 py-3 text-right whitespace-nowrap">
                                @if ($p->previewApp)
                                    <a href="{{ route('laravel.show', $p->previewApp->id) }}" wire:navigate class="{{ $link }}">{{ __('Manage') }}</a>
                                    @if ($operate && $p->previewApp->canDeploy())<button type="button" wire:click="redeploy({{ $p->id }})" class="{{ $link }}">{{ __('Deploy') }}</button>@endif
                                @elseif ($operate && $p->status === 'failed')
                                    <button type="button" wire:click="retry({{ $p->id }})" class="{{ $link }}">{{ __('Try again') }}</button>
                                @endif
                                @if ($operate && $p->status !== 'deleting')
                                    <button type="button" wire:click="delete({{ $p->id }})" wire:confirm="{{ __('Delete :p with its files and database?', ['p' => $p->domain()]) }}" class="{{ $link }} hover:text-crit">{{ __('Delete') }}</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-5 py-10 text-center"><p class="font-medium">{{ __('No preview environments') }}</p><p class="mt-1 text-[13px] text-muted">{{ __('Turn on pull request previews or preview a branch by hand.') }}</p></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="border-t border-line px-5 py-3 text-2xs text-muted"><x-t text="Each preview is a separate site in the :name account; it is pulled with the application's deploy key and runs no queue worker or scheduler. It is redeployed when a new commit arrives on the pull request. When deleted, the site, files, database, certificate and DNS record go."><x-slot:name><span class="font-mono">{{ $app->site->systemUser->name }}</span></x-slot:name></x-t></p>
    @endunless

    {{-- 打开分支预览 --}}
    <x-modal :title="__('Open a branch preview')" show="creating" size="max-w-md">
        <form wire:submit="create">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Open a branch preview') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <div>
                    <label for="pv-branch" class="mb-1.5 block">{{ __('Branch') }}</label>
                    <input id="pv-branch" wire:model.live.debounce.300ms="branch" placeholder="{{ __('feature/new-checkout') }}" spellcheck="false" autocomplete="off"
                           class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('branch') ? 'border-crit' : 'border-line' }}">
                    @error('branch')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1 text-2xs text-muted"><x-t text="Address: :part"><x-slot:part><span class="font-mono">{{ \App\Services\Laravel\Previews::nameFor($branch ?: 'branch') }}.{{ $domain }}</span></x-slot:part></x-t></p>@enderror
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('creating', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Open preview') }}</button>
            </div>
        </form>
    </x-modal>
</div>
