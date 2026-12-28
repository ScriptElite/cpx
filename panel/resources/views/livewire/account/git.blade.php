@php
    use App\Support\When;
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $row = 'grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6';
    $icons = ['github' => 'github', 'gitlab' => 'gitlab', 'bitbucket' => 'git-branch'];
@endphp
<div class="space-y-6">
    <div>
        <h1 class="text-[22px] font-semibold tracking-tight">{{ __('Git accounts') }}</h1>
        <p class="mt-1 text-[13px] text-muted">{{ __('Repositories of the account you connect are picked from a list in Git deployment and the Laravel install; Cpx adds the deploy key and webhook to the repository itself.') }}</p>
    </div>

    <x-account-nav current="account.git" />

    <section class="rounded-xl border border-line bg-surface">
        @if ($rows->isEmpty())
            <div class="px-5 py-10 text-center text-[13.5px]">
                <p class="font-medium">{{ __('Git account connections are not turned on') }}</p>
                @if (auth()->user()->isFullAdmin())
                    <p class="mt-1 text-[13px] text-muted"><x-t text="Turn on the GitHub, GitLab or Bitbucket connection under :link."><x-slot:link><a href="{{ route('settings.git') }}" wire:navigate class="text-accent hover:underline">{{ __('Tools & Settings → Git providers') }}</a></x-slot:link></x-t></p>
                @else
                    <p class="mt-1 text-[13px] text-muted">{{ __('When the server administrator turns on the GitHub, GitLab or Bitbucket connection, you can connect your account here. Until then, type the repository address.') }}</p>
                @endif
            </div>
        @else
            <div class="max-w-4xl divide-y divide-line px-5 text-[13.5px]">
                @foreach ($rows as $key => $r)
                    <div class="{{ $row }}" wire:key="git-{{ $key }}">
                        <span class="flex items-center gap-2 sm:pt-2"><x-icon :name="$icons[$key]" />{{ $r['label'] }}</span>
                        <div>
                            @if ($r['account'])
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                    <span class="font-mono text-[14px]">{{ $r['account']->username }}</span>
                                    <span class="text-[13px] text-muted">{{ __('connected :when', ['when' => When::withTime($r['account']->created_at)]) }}</span>
                                    <span class="ml-auto flex gap-2">
                                        @if ($r['enabled'])
                                            <a href="{{ route('git.connect', [$key, 'return' => route('account.git', absolute: false)]) }}" class="{{ $btn }}"><x-icon name="refresh-cw" />{{ __('Connect again') }}</a>
                                        @endif
                                        <button type="button" wire:click="$set('disconnectingId', {{ $r['account']->id }})" class="{{ $btn }}"><x-icon name="unplug" />{{ __('Disconnect') }}</button>
                                    </span>
                                </div>
                                @php $used = $r['account']->git_repositories_count + $r['account']->laravel_apps_count; @endphp
                                <p class="mt-1.5 text-2xs text-muted">
                                    @if (! $r['enabled'])
                                        {{ __('This connection was turned off on the server; repositories cannot be listed.') }}
                                    @elseif ($used)
                                        {{ trans_choice(':count repository was picked with this account.|:count repositories were picked with this account.', $used) }}
                                    @else
                                        {{ __('Your repositories are listed in Git deployment and the Laravel install.') }}
                                    @endif
                                </p>
                            @else
                                <a href="{{ route('git.connect', [$key, 'return' => route('account.git', absolute: false)]) }}" class="{{ $primary }} w-fit"><x-icon name="plug" />{{ __('Connect with :provider', ['provider' => $r['label']]) }}</a>
                                <p class="mt-1.5 text-2xs text-muted">{{ __('After you allow Cpx on :provider, you come back here.', ['provider' => $r['label']]) }}</p>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <x-modal :title="__('Disconnect the Git account')" show="disconnectingId" close="$wire.disconnectingId = null" size="max-w-md">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Disconnect the Git account') }}</h2>
        <div class="space-y-3 p-5 text-[13.5px]">
            @if ($disconnecting)
                <p><x-t text="The :provider account :name will no longer be used in Cpx."><x-slot:provider>{{ \App\Services\Git\GitProviders::LABELS[$disconnecting->provider] ?? '' }}</x-slot:provider><x-slot:name><span class="font-mono">{{ $disconnecting->username }}</span></x-slot:name></x-t></p>
                <p class="text-muted">{{ __('Repositories picked with this account keep deploying (with their deploy key). But when a repository is disconnected, Cpx can no longer remove the key and webhook from it for you.') }}</p>
                <p class="text-muted">{{ __('You can also revoke Cpx\'s access in the provider\'s settings (Authorized OAuth Apps / Applications).') }}</p>
            @endif
        </div>
        <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
            <button type="button" wire:click="$set('disconnectingId', null)" class="{{ $btn }}">{{ __('Cancel') }}</button>
            <button type="button" wire:click="disconnect" class="flex h-9 items-center gap-2 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit hover:brightness-110">{{ __('Disconnect') }}</button>
        </div>
    </x-modal>
</div>
