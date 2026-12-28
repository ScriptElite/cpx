@php
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2';
    $row = 'grid items-start gap-2 py-4 sm:grid-cols-[200px_1fr] sm:gap-6';
    $icons = ['github' => 'github', 'gitlab' => 'gitlab', 'bitbucket' => 'git-branch'];
    $idLabel = ['github' => 'Client ID', 'gitlab' => 'Application ID', 'bitbucket' => 'Key'];
    $secretLabel = ['github' => 'Client secret', 'gitlab' => 'Secret', 'bitbucket' => 'Secret'];
    $steps = [
        'github' => __('In GitHub, open Settings → Developer settings → OAuth Apps → New OAuth App. Enter the panel\'s address as the Homepage URL and the address below as the Authorization callback URL. Enter the Client ID and a key made with "Generate a new client secret" here.'),
        'gitlab' => __('In GitLab, open Edit profile → Applications → Add new application. Enter the address below as the Redirect URI, keep Confidential ticked and choose only the api scope. For your own GitLab server, create the application there.'),
        'bitbucket' => __('In Bitbucket, open the workspace\'s Settings → OAuth consumers → Add consumer and enter the address below as the Callback URL. Permissions: Account Read, Repositories Admin, Webhooks Read and write. Enter the Key and Secret it creates here.'),
    ];
@endphp
<x-settings-page current="settings.git" :title="__('Git providers')" :description="__('People connect their GitHub, GitLab or Bitbucket accounts and pick their repositories from a list; Cpx adds the deploy key and webhook to the repository itself. Create an OAuth application on each provider.')">
    <section class="rounded-xl border border-line bg-surface">
        @unless ($named)
            <p class="flex items-start gap-2 border-b border-line bg-warn-soft px-5 py-3 text-[13px]">
                <x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />
                <span><x-t text="The panel has no name, so the callback addresses start with :base. If you give the panel a name (General settings), update the address on the providers too; webhooks are also added without certificate verification."><x-slot:base><span class="font-mono">{{ $panelBase }}</span></x-slot:base></x-t></span>
            </p>
        @endunless
        <div class="divide-y divide-line px-5 text-[13.5px]">
            @foreach ($rows as $key => $r)
                <div class="{{ $row }}" wire:key="provider-{{ $key }}">
                    <span class="flex items-center gap-2 font-medium sm:pt-2"><x-icon :name="$icons[$key]" />{{ $r['label'] }}</span>
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                        <div class="min-w-0 flex-1">
                            @if ($r['on'])
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-ok-soft px-2 py-0.5 text-2xs font-medium text-ok"><i class="size-1.5 rounded-full bg-ok"></i>{{ __('On') }}</span>
                                <span class="ml-2 font-mono text-[13px] break-all">{{ $r['client_id'] }}</span>
                                @if ($key === 'gitlab')<span class="ml-1 font-mono text-[13px] text-muted">· {{ $r['url'] }}</span>@endif
                                <p class="mt-1 text-2xs text-muted">{{ $r['accounts'] ? trans_choice(':count account connected.|:count accounts connected.', $r['accounts']) : __('No account connected yet.') }}</p>
                            @else
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-surface-2 px-2 py-0.5 text-2xs font-medium text-muted"><i class="size-1.5 rounded-full bg-muted"></i>{{ __('Off') }}</span>
                                <p class="mt-1 text-2xs text-muted">{{ __('People type the repository address.') }}</p>
                            @endif
                        </div>
                        <div class="flex gap-2">
                            <button type="button" wire:click="edit('{{ $key }}')" class="{{ $btn }}"><x-icon :name="$r['on'] ? 'pencil' : 'plug'" />{{ $r['on'] ? __('Edit') : __('Set up') }}</button>
                            @if ($r['on'])
                                <button type="button" wire:click="$set('turningOff', '{{ $key }}')" class="{{ $btn }}">{{ __('Turn off') }}</button>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    @if ($editing)
        @php $r = $rows[$editing]; @endphp
        <x-modal :title="__(':provider connection', ['provider' => $r['label']])" show="editing" close="$wire.editing = null" size="max-w-2xl">
            <form wire:submit="save">
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __(':provider connection', ['provider' => $r['label']]) }}</h2>
                <div class="space-y-4 p-5 text-[13.5px]">
                    <p class="text-muted">{{ $steps[$editing] }} <a href="{{ $r['register'] }}" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-accent hover:underline">{{ __('Open in :app', ['app' => $r['label']]) }}<x-icon name="external-link" class="size-3.5" /></a></p>
                    <div class="grid items-start gap-x-4 gap-y-3 sm:grid-cols-[10rem_minmax(0,1fr)]">
                        <span class="sm:pt-2">{{ __('Callback URL') }}</span>
                        <div x-data="{ copied: false }" class="flex min-w-0 items-center gap-2">
                            <span class="min-w-0 flex-1 rounded-md border border-line bg-surface-2 px-3 py-2 font-mono text-[12.5px] break-all">{{ $r['callback'] }}</span>
                            <button type="button" @click="navigator.clipboard.writeText(@js($r['callback'])); copied = true; setTimeout(() => copied = false, 2000)" class="h-9 shrink-0 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2"><span x-show="! copied">{{ __('Copy') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span></button>
                        </div>

                        @if ($editing === 'gitlab')
                            <label for="gp-url" class="sm:pt-2">{{ __('Server address') }}</label>
                            <div>
                                <input id="gp-url" wire:model="form.gitlab.url" spellcheck="false" autocomplete="off" placeholder="https://gitlab.com" class="{{ $field }} font-mono {{ $errors->has('form.gitlab.url') ? 'border-crit' : 'border-line' }}">
                                @error('form.gitlab.url')<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1.5 text-2xs text-muted">{{ __('GitLab.com or your own GitLab server.') }}</p>@enderror
                            </div>
                        @endif

                        <label for="gp-id" class="sm:pt-2">{{ $idLabel[$editing] }}</label>
                        <div>
                            <input id="gp-id" wire:model="form.{{ $editing }}.client_id" spellcheck="false" autocomplete="off" class="{{ $field }} font-mono {{ $errors->has("form.{$editing}.client_id") ? 'border-crit' : 'border-line' }}">
                            @error("form.{$editing}.client_id")<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@enderror
                        </div>

                        <label for="gp-secret" class="sm:pt-2">{{ $secretLabel[$editing] }}</label>
                        <div>
                            <input id="gp-secret" type="password" wire:model="form.{{ $editing }}.client_secret" spellcheck="false" autocomplete="new-password"
                                   placeholder="{{ $r['has_secret'] ? __('saved · type a new one to change it') : '' }}"
                                   class="{{ $field }} font-mono {{ $errors->has("form.{$editing}.client_secret") ? 'border-crit' : 'border-line' }}">
                            @error("form.{$editing}.client_secret")<p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>@else<p class="mt-1.5 text-2xs text-muted">{{ __('Stored encrypted and never shown again.') }}</p>@enderror
                        </div>
                    </div>
                </div>
                <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('editing', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
                </div>
            </form>
        </x-modal>
    @endif

    <x-modal :title="__('Turn off the Git provider')" show="turningOff" close="$wire.turningOff = null" size="max-w-md">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Turn off the Git provider') }}</h2>
        <div class="space-y-3 p-5 text-[13.5px]">
            @if ($turningOff)
                <p>{{ __('The :provider application details are deleted; repositories can no longer be picked from a list.', ['provider' => $rows[$turningOff]['label']]) }}</p>
                <p class="text-muted">{{ __('Repositories picked before keep deploying. Connected accounts are not deleted; they are used again when the connection is turned back on.') }}</p>
            @endif
        </div>
        <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
            <button type="button" wire:click="$set('turningOff', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
            <button type="button" wire:click="turnOff" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit hover:brightness-110">{{ __('Turn off') }}</button>
        </div>
    </x-modal>
</x-settings-page>
