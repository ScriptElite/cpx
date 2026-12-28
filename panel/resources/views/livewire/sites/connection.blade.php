@php
    use App\Services\Files\SshAccess;
    $link = 'inline-flex items-center gap-1 text-[13px] text-accent hover:underline';
    $copy = fn (string $value) => '<button type="button" x-data="{ done: false }" @click="navigator.clipboard.writeText('.e(json_encode($value)).'); done = true; setTimeout(() => done = false, 1500)" class="shrink-0 text-[12.5px] text-accent hover:underline"><span x-show="!done">'.e(__('Copy')).'</span><span x-show="done" x-cloak>'.e(__('Copied')).'</span></button>';
    $sftpRows = [__('Protocol') => 'SFTP', __('Server') => $site->domain, __('Port') => (string) $port];
@endphp
<div class="space-y-6">
    <div>
        <x-site-header :site="$site" active="files" :tool="__('Connection details')" />
        <h1 class="mt-6 text-[18px] font-semibold tracking-tight">{{ __('Connection details') }}</h1>
        <p class="mt-1 max-w-3xl text-[13px] text-muted">{{ __('What to type into a file transfer program, your application\'s settings or a terminal. Cpx does not keep passwords; a forgotten one is replaced on its own page.') }}</p>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="divide-y divide-line px-5 text-[13.5px]">
            {{-- 服务器 --}}
            <div class="grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6">
                <div>
                    <p class="font-medium">{{ __('Server') }}</p>
                    <p class="mt-0.5 text-2xs text-muted">{{ __('Use the IP address if the domain does not point to this server yet') }}</p>
                </div>
                <dl class="min-w-0 divide-y divide-line rounded-lg border border-line">
                    @foreach (array_filter([__('Domain') => $site->domain, __('IP address') => $ip, __('System user') => $account->name]) as $label => $value)
                        <div class="flex items-center gap-3 px-3 py-2">
                            <dt class="w-28 shrink-0 text-muted sm:w-36">{{ $label }}</dt>
                            <dd class="min-w-0 flex-1 font-mono text-[13px] break-all sm:truncate" title="{{ $value }}">{{ $value }}</dd>
                            {!! $copy($value) !!}
                        </div>
                    @endforeach
                </dl>
            </div>

            {{-- SFTP --}}
            <div class="grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6">
                <div>
                    <p class="font-medium">{{ __('File transfer (SFTP)') }}</p>
                    <p class="mt-0.5 text-2xs text-muted">{{ __('FileZilla, WinSCP or Cyberduck. Plain (unencrypted) FTP is not supported.') }}</p>
                </div>
                <div class="min-w-0 space-y-3">
                    <dl class="min-w-0 divide-y divide-line rounded-lg border border-line">
                        @foreach ($sftpRows as $label => $value)
                            <div class="flex items-center gap-3 px-3 py-2">
                                <dt class="w-28 shrink-0 text-muted sm:w-36">{{ $label }}</dt>
                                <dd class="min-w-0 flex-1 font-mono text-[13px] break-all sm:truncate">{{ $value }}</dd>
                                {!! $copy($value) !!}
                            </div>
                        @endforeach
                    </dl>
                    @if ($ftpAccounts->isEmpty())
                        <p class="text-muted">{{ __('No FTP accounts yet.') }}</p>
                    @else
                        <ul class="divide-y divide-line rounded-lg border border-line">
                            @foreach ($ftpAccounts as $ftpAccount)
                                <li wire:key="ftp-{{ $ftpAccount->id }}" class="flex items-center gap-3 px-3 py-2">
                                    <x-icon name="user" class="shrink-0 text-muted" />
                                    <span class="min-w-0 flex-1 font-mono text-[13px] break-all sm:truncate">{{ $ftpAccount->name }}</span>
                                    <span class="hidden min-w-0 truncate font-mono text-[12.5px] text-muted sm:block" title="{{ __('Folder opened on connecting') }}">{{ $ftpAccount->remoteFolder() }}</span>
                                    {!! $copy($ftpAccount->name) !!}
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <a href="{{ route('sites.ftp', $site) }}" wire:navigate class="{{ $link }}">{{ $ftpAccounts->isEmpty() ? __('Add an FTP account') : __('FTP accounts and passwords') }}<x-icon name="chevron-right" class="size-3.5" /></a>
                </div>
            </div>

            {{-- 数据库 --}}
            <div class="grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6">
                <div>
                    <p class="font-medium">{{ __('Databases') }}</p>
                    <p class="mt-0.5 text-2xs text-muted">{{ __('The site\'s code runs on the same server, so the address is 127.0.0.1') }}</p>
                </div>
                <div class="min-w-0 space-y-3">
                    @if ($databases->isEmpty())
                        <p class="text-muted">{{ __('This site has no databases.') }}</p>
                    @else
                        <ul class="divide-y divide-line rounded-lg border border-line">
                            @foreach ($databases as $database)
                                @php $conn = $database->connection('', ''); @endphp
                                <li wire:key="db-{{ $database->id }}" class="px-3 py-2.5">
                                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                        <span class="min-w-0 truncate font-mono text-[13px] font-medium">{!! e($database->name) !!}</span>
                                        <span class="rounded bg-surface-2 px-1.5 py-0.5 text-2xs text-muted">{{ $serverLabels[$database->server] ?? $database->serverLabel() }}</span>
                                        <span class="font-mono text-[12.5px] text-muted">{{ $conn['host'] }}:{{ $conn['port'] }}</span>
                                        <a href="{{ route('databases.manager', $database) }}" target="_blank" rel="noopener" class="ml-auto {{ $link }}">{{ $database->managerLabel() }}<x-icon name="external-link" class="size-3.5" /></a>
                                    </div>
                                    <p class="mt-1 text-[12.5px] text-muted">
                                        {{ __('Users') }}:
                                        @forelse ($database->users as $dbUser)
                                            <span class="font-mono text-fg">{{ $dbUser->name }}</span>@if (! $loop->last), @endif
                                        @empty
                                            {{ __('None') }}
                                        @endforelse
                                    </p>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <a href="{{ route('databases.index', ['site' => $site->id]) }}" wire:navigate class="{{ $link }}">{{ $databases->isEmpty() ? __('Add a database') : __('Databases and passwords') }}<x-icon name="chevron-right" class="size-3.5" /></a>
                </div>
            </div>

            {{-- SSH --}}
            <div class="grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6">
                <div>
                    <p class="font-medium">SSH</p>
                    <p class="mt-0.5 text-2xs text-muted"><x-t text="As the system user :user, with a key or a password"><x-slot:user><span class="font-mono">{{ $account->name }}</span></x-slot:user></x-t></p>
                </div>
                <div class="min-w-0 space-y-3">
                    @if ($ssh === null)
                        <p class="text-muted">{{ __('Not in your plan') }}</p>
                    @elseif ($sshAccess === SshAccess::OFF)
                        <p class="text-muted">{{ __('SSH access is off.') }}</p>
                        <a href="{{ route('sites.ssh', $site) }}" wire:navigate class="{{ $link }}">{{ __('Turn on SSH access') }}<x-icon name="chevron-right" class="size-3.5" /></a>
                    @else
                        <dl class="min-w-0 divide-y divide-line rounded-lg border border-line">
                            @foreach ([__('Access') => __(SshAccess::LABELS[$sshAccess]), __('User') => $ssh['user'], 'SFTP' => $ssh['sftp']] + ($ssh['ssh'] ? ['SSH' => $ssh['ssh']] : []) as $label => $value)
                                <div class="flex items-center gap-3 px-3 py-2">
                                    <dt class="w-28 shrink-0 text-muted sm:w-36">{{ $label }}</dt>
                                    <dd @class(['min-w-0 flex-1 break-all sm:truncate', 'font-mono text-[13px]' => $label !== __('Access')]) title="{{ $value }}">{{ $value }}</dd>
                                    @if ($label !== __('Access'))
                                        {!! $copy($value) !!}
                                    @endif
                                </div>
                            @endforeach
                        </dl>
                        <a href="{{ route('sites.ssh', $site) }}" wire:navigate class="{{ $link }}">{{ __('SSH keys and password') }}<x-icon name="chevron-right" class="size-3.5" /></a>
                    @endif
                </div>
            </div>
        </div>
    </section>
</div>
