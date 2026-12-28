@php
    use App\Services\Files\SshAccess;
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $admin = auth()->user()->is_admin;
    $modes = [
        SshAccess::OFF => [__('Off'), __('Nobody can connect as this user over SSH or SFTP. FTP accounts are not affected.')],
        SshAccess::SFTP => [__('SFTP only'), __('File access locked in :home; no commands can be run.', ['home' => '/home/'.$account->name])],
        SshAccess::SHELL => [__('SFTP and shell'), __('A command line (bash) on the server as this user. Composer, Git and Artisan can run, and an SSH tunnel to the database can be opened. Only an administrator turns it on.')],
    ];
    $on = $account->ssh_access !== SshAccess::OFF;
    $copy = fn (string $value) => '<button type="button" x-data="{ done: false }" @click="navigator.clipboard.writeText('.e(json_encode($value)).'); done = true; setTimeout(() => done = false, 1500)" class="shrink-0 text-[12.5px] text-accent hover:underline"><span x-show="!done">'.e(__('Copy')).'</span><span x-show="done" x-cloak>'.e(__('Copied')).'</span></button>';
@endphp
<div class="space-y-6">
    <div>
        <x-site-header :site="$site" active="overview" :tool="__('SSH access')" />
        <div class="mt-6 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
            <h1 class="text-[18px] font-semibold tracking-tight">{{ __('SSH access') }}</h1>
            <div class="flex flex-wrap gap-2">
                @if ($account->ssh_access === SshAccess::SHELL && auth()->user()->isFullAdmin())
                    <a href="{{ route('sites.terminal', $site) }}" wire:navigate class="{{ $btn }}"><x-icon name="square-terminal" />{{ __('SSH terminal') }}</a>
                @endif
                <a href="{{ route('sites.ftp', $site) }}" wire:navigate class="{{ $btn }}"><x-icon name="hard-drive-upload" />{{ __('FTP accounts') }}</a>
            </div>
        </div>
        <p class="mt-1 max-w-3xl text-[13px] text-muted">
            <x-t text="Connect as the site's system user :user with an SSH key or a password. Uploaded files belong to the site like its own. To open one folder to someone else, an FTP account fits better."><x-slot:user><span class="font-mono text-fg">{{ $account->name }}</span></x-slot:user></x-t>
        </p>
    </div>

    @if ($suspended)
        <p class="flex gap-2 rounded-lg bg-warn-soft px-4 py-3 text-[13px] text-warn"><x-icon name="lock" class="mt-0.5 shrink-0" />{{ __('The customer is suspended: the settings stay, but nobody can connect until the suspension ends.') }}</p>
    @endif

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="divide-y divide-line px-5 text-[13.5px]">
            {{-- 访问 --}}
            <form wire:submit="saveAccess" class="grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6">
                <div>
                    <p class="font-medium">{{ __('Access') }}</p>
                    <p class="mt-0.5 text-2xs text-muted">
                        @if ($otherSites->isNotEmpty())
                            {{ __('Also opens the user\'s other sites: :sites', ['sites' => $otherSites->join(', ')]) }}
                        @else
                            {{ __('Used by this site only') }}
                        @endif
                    </p>
                </div>
                <div class="space-y-2.5">
                    @foreach ($modes as $mode => [$label, $help])
                        @php $locked = $mode === SshAccess::SHELL && ! $admin && $account->ssh_access !== SshAccess::SHELL; @endphp
                        <label @class(['flex items-start gap-2.5', 'opacity-50' => $locked])>
                            <input type="radio" wire:model="access" value="{{ $mode }}" @disabled($locked) class="mt-0.5 size-4 accent-accent">
                            <span>{{ $label }}
                                @if ($mode === SshAccess::SHELL && ! $admin)
                                    <span class="ml-1 rounded bg-surface-2 px-1.5 py-0.5 text-2xs text-muted">{{ __('Administrator only') }}</span>
                                @endif
                                <span class="block text-[12.5px] text-muted">{{ $help }}</span>
                            </span>
                        </label>
                    @endforeach
                    <div class="pt-1">
                        <button type="submit" wire:loading.attr="disabled" class="{{ $btn }}">
                            <span wire:loading.remove wire:target="saveAccess">{{ __('Save') }}</span>
                            <span wire:loading wire:target="saveAccess">{{ __('Applying…') }}</span>
                        </button>
                    </div>
                </div>
            </form>

            {{-- 链接 --}}
            @if ($on)
                <div class="grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <div>
                        <p class="font-medium">{{ __('Connection details') }}</p>
                        <p class="mt-0.5 text-2xs text-muted">{{ __('FileZilla, WinSCP, Cyberduck or a terminal') }}</p>
                    </div>
                    <dl class="divide-y divide-line rounded-lg border border-line">
                        @foreach ([__('Server') => $connection['host'], __('Port') => (string) $connection['port'], __('User') => $connection['user'], 'SFTP' => $connection['sftp']] + ($connection['ssh'] ? ['SSH' => $connection['ssh']] : []) as $label => $value)
                            <div class="flex items-center gap-3 px-3 py-2">
                                <dt class="w-20 shrink-0 text-muted">{{ $label }}</dt>
                                <dd class="min-w-0 flex-1 truncate font-mono text-[13px]" title="{{ $value }}">{{ $value }}</dd>
                                {!! $copy($value) !!}
                            </div>
                        @endforeach
                    </dl>
                </div>
            @endif

            {{-- SSH 密钥 --}}
            <div class="grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6">
                <div>
                    <p class="font-medium">{{ __('SSH keys') }}</p>
                    <p class="mt-0.5 text-2xs text-muted">{{ __('The recommended way to sign in. Add the public key (.pub).') }}</p>
                </div>
                <div class="min-w-0">
                    @if ($keys->isEmpty())
                        <p class="text-muted">{{ __('No keys yet.') }}</p>
                    @else
                        <ul class="divide-y divide-line rounded-lg border border-line">
                            @foreach ($keys as $key)
                                <li wire:key="key-{{ $key->id }}" class="flex items-center gap-3 px-3 py-2.5">
                                    <x-icon name="key-round" class="shrink-0 text-muted" />
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate font-medium">{!! e($key->name) !!} <span class="ml-1 rounded bg-surface-2 px-1.5 py-0.5 text-2xs font-normal text-muted">{{ $key->typeLabel() }}</span></p>
                                        <p class="truncate font-mono text-[12px] text-muted" title="{{ $key->fingerprint }}">{{ $key->fingerprint }}</p>
                                    </div>
                                    <span class="num hidden shrink-0 text-2xs text-muted sm:block">{{ \App\Support\When::date($key->created_at) }}</span>
                                    <button type="button" wire:click="confirmDelete({{ $key->id }})" class="shrink-0 text-[13px] text-crit hover:underline">{{ __('Delete') }}</button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <button type="button" wire:click="openAdd" class="{{ $btn }} mt-3"><x-icon name="plus" />{{ __('Add key') }}</button>
                </div>
            </div>

            {{-- 密码 --}}
            <div class="grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6">
                <div>
                    <p class="font-medium">{{ __('Password sign-in') }}</p>
                    <p class="mt-0.5 text-2xs text-muted">{{ __('Optional. Cpx does not store the password.') }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    @if ($account->ssh_password_at)
                        <x-status-badge :status="new \App\Support\Badge(__('On'), 'ok')" />
                        <span class="num text-[13px] text-muted">{{ __('Password set on :date', ['date' => \App\Support\When::dateTime($account->ssh_password_at)]) }}</span>
                    @else
                        <x-status-badge :status="new \App\Support\Badge(__('Off'), 'muted')" />
                    @endif
                    <div class="flex w-full flex-wrap gap-2">
                        <button type="button" wire:click="newPassword" wire:loading.attr="disabled" class="{{ $btn }}"><x-icon name="refresh-cw" class="size-3.5" />{{ $account->ssh_password_at ? __('Set a new password') : __('Set a password') }}</button>
                        @if ($account->ssh_password_at)
                            <button type="button" wire:click="$set('removingPassword', true)" class="h-9 px-1 text-[13px] text-crit hover:underline">{{ __('Turn password sign-in off') }}</button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
        <p class="border-t border-line px-5 py-3 text-2xs text-muted">
            <x-t text="Repeated failed sign-ins are blocked by Fail2ban. Port :port, server :host."><x-slot:port><span class="num font-mono">{{ $connection['port'] }}</span></x-slot:port><x-slot:host><span class="font-mono">{{ $connection['host'] }}</span></x-slot:host></x-t>
        </p>
    </section>

    {{-- 添加密钥 --}}
    <x-modal :title="__('Add key')" show="adding">
        <form wire:submit="addKey">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Add key') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <div class="grid items-start gap-x-4 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]">
                    <label for="key-name" class="sm:pt-2">{{ __('Name') }}</label>
                    <div>
                        <input id="key-name" wire:model="keyName" maxlength="100" placeholder="{{ __('optional, for example Laptop') }}" class="h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent {{ $errors->has('keyName') ? 'border-crit' : 'border-line' }}">
                        @error('keyName') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                    <label for="key-value" class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Public key') }}</label>
                    <div>
                        <textarea id="key-value" wire:model="publicKey" rows="5" required spellcheck="false" placeholder="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA… sercan@laptop" class="w-full rounded-md border bg-surface px-3 py-2 font-mono text-[12.5px] break-all outline-none focus:border-accent {{ $errors->has('publicKey') ? 'border-crit' : 'border-line' }}"></textarea>
                        @error('publicKey')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted"><x-t text="The contents of :file on your computer. If you have none, create one with :command."><x-slot:file><span class="font-mono">~/.ssh/id_ed25519.pub</span></x-slot:file><x-slot:command><span class="font-mono">ssh-keygen -t ed25519</span></x-slot:command></x-t></p>
                        @enderror
                    </div>
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('adding', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="{{ $primary }}">
                    <span wire:loading.remove wire:target="addKey">{{ __('Add key') }}</span>
                    <span wire:loading wire:target="addKey">{{ __('Applying…') }}</span>
                </button>
            </div>
        </form>
    </x-modal>

    {{-- 密钥删除确认 --}}
    @php $deleting = $deletingId ? $keys->firstWhere('id', $deletingId) : null; @endphp
    <div x-data x-show="$wire.deletingId !== null" x-cloak class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.deletingId = null">
        <div class="w-full max-w-md rounded-xl border border-line bg-surface p-5 text-[13.5px] shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Delete the key') }}">
            <p class="font-semibold">{{ __('Delete key :name?', ['name' => $deleting?->name]) }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('The key stops signing in at once; open sessions continue. You can undo this for 10 minutes.') }}</p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('deletingId', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="deleteKey" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Delete the key') }}</button>
            </div>
        </div>
    </div>

    {{-- 关闭密码登录确认 --}}
    <x-modal :title="__('Turn password sign-in off')" show="removingPassword" size="max-w-md">
        <div class="p-5 text-[13.5px]">
            <p class="font-semibold">{{ __('Turn password sign-in off?') }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('From now on only SSH keys sign in. If you undo this, the same password works again.') }}</p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('removingPassword', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="removePassword" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Turn off') }}</button>
            </div>
        </div>
    </x-modal>

    {{-- 密码仅显示一次 --}}
    @if ($credentials)
        <div x-data class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.set('credentials', null)">
            <div class="w-full max-w-lg rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Connection details') }}">
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Connection details') }}</h2>
                <div class="space-y-4 p-5 text-[13.5px]">
                    <p class="flex gap-2 rounded-lg bg-warn-soft p-3 text-[13px]">
                        <x-icon name="key-round" class="mt-0.5 shrink-0 text-warn" />
                        <span>{{ __('Copy the password now. Cpx does not keep passwords; it is not shown again once this window closes, and you can set a new one if needed.') }}</span>
                    </p>
                    <dl class="divide-y divide-line rounded-lg border border-line">
                        @foreach ($credentials as $label => $value)
                            <div class="flex items-center gap-3 px-3 py-2">
                                <dt class="w-24 shrink-0 text-muted">{{ $label }}</dt>
                                <dd class="min-w-0 flex-1 truncate font-mono text-[13px]">{{ $value }}</dd>
                                {!! $copy($value) !!}
                            </div>
                        @endforeach
                    </dl>
                    @if (! $on)
                        <p class="text-2xs text-muted">{{ __('The password does not work while access is off; turn SFTP on above.') }}</p>
                    @endif
                </div>
                <div class="flex justify-end border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('credentials', null)" class="{{ $primary }}">{{ __('Copied, close') }}</button>
                </div>
            </div>
        </div>
    @endif
</div>
