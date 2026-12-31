@php
    $ssl = $site->sslState();
    $user = auth()->user();
    $owner = $site->customer();
    // 客户套餐不包含的工具。
    $missing = fn (string $feature) => $user->allows($feature) ? null : __('Not in your plan');
    $certificate = $site->certificate;
    $laravel = $site->laravelApp;
    $lastBackup = \App\Models\BackupItem::with('backup')->where('site_id', $site->id)->where('status', 'succeeded')
        ->whereHas('backup', fn ($q) => $q->usable())->latest('id')->first();
    $monthStats = app(\App\Services\Stats\SiteStats::class)->totals([$site->id], 'this-month');
    $diskTotal = app(\App\Services\Stats\DiskBreakdown::class)->site($site)['total'];
    $backupText = $lastBackup ? \App\Support\When::dateTime($lastBackup->backup->created_at) : __('None yet');
    $wordpress = $site->wordpress;
    $cache = \App\Services\Sites\SiteCache::settings($site);
    $copyCount = $site->copies()->count();
    $httpOnly = $site->status === \App\Enums\SiteStatus::Active && ! $site->hasHttps() && ! $ssl->isBusy();
    $mailOn = $mail && $mail->status !== \App\Enums\MailDomainStatus::Deleting;
    // 文档根目录从站点主目录之后开始显示，悬停时显示完整路径。
    $home = $site->systemUser->home;
    $docRoot = $site->document_root === null ? null
        : ($home && str_starts_with($site->document_root, rtrim($home, '/').'/') ? '~/'.substr($site->document_root, strlen(rtrim($home, '/')) + 1) : $site->document_root);
    $wordpressTool = ['blocks', 'WordPress', match (true) {
        $wordpress === null => __('Not installed'),
        $wordpress->status === \App\Models\WordPressInstall::INSTALLING => __('Installing'),
        $wordpress->status === \App\Models\WordPressInstall::FAILED => __('Installation failed'),
        $wordpress->update_count > 0 => trans_choice(':count update|:count updates', $wordpress->update_count),
        default => 'WordPress '.($wordpress->version ?? ''),
    }, route('sites.wordpress', $site), match (true) {
        $wordpress === null => 'muted',
        $wordpress->status === \App\Models\WordPressInstall::FAILED => 'crit',
        $wordpress->update_count > 0 => 'warn',
        default => null,
    }];
    $laravelTool = $missing('laravel') ? ['layers', 'Laravel', $missing('laravel'), null, 'muted'] : ($laravel
        ? ['layers', 'Laravel', $laravel->status === \App\Enums\LaravelAppStatus::Active ? 'Laravel '.($laravel->laravel_version ? \Illuminate\Support\Str::of($laravel->laravel_version)->explode('.')->take(2)->implode('.') : '') : $laravel->status->label(), route('laravel.show', $laravel)]
        : ['layers', 'Laravel', __('Not installed'), route('laravel.index', ['site' => $site->id]), 'muted']);
    // 站点工具，按用途分组：[键, 名称, 图标, 分区页面, 工具]。
    // 工具为 [图标, 名称, 状态, 链接, 色调, 是否在新标签页打开, 提示]；色调
    // 决定状态颜色（warn、crit、ok），“muted”表示尚未设置，
    // “off”表示该工具需要先开启某项功能。
    $groups = [
        ['files', __('Files and databases'), 'folder', route('sites.files', $site), [
            ['folder', __('File Manager'), $docRoot ?? __('Browse the files'), route('sites.files', $site), null, false, $site->document_root],
            ['hard-drive-upload', __('FTP accounts'), $ftpAccounts ? __(':ftp_accounts account|:ftp_accounts accounts', ['ftp_accounts' => $ftpAccounts]) : __('None'), route('sites.ftp', $site), $ftpAccounts ? null : 'muted'],
            ['database', __('Databases'), $databases ? __(':databases database|:databases databases', ['databases' => $databases]) : __('None'), route('sites.databases', $site), $databases ? null : 'muted'],
            ['key-round', __('Connection details'), __('SFTP, database, SSH'), route('sites.connection', $site)],
            ['hard-drive', __('Disk usage'), $site->disk_bytes === null ? __('Not measured') : \App\Support\Bytes::format($diskTotal), route('sites.disk', $site)],
            ['copy', __('Copy site'), $site->copy_of_id ? __('Copy of a site') : ($copyCount ? trans_choice(':count copy|:count copies', $copyCount) : __('No copies')), route('sites.copy', $site), $site->copy_of_id || $copyCount ? null : 'muted'],
        ]],
        ['mail', __('Email'), 'mail', $missing('mail') ? null : route('sites.mail', $site), $missing('mail') ? [
            ['mail', __('Mailboxes'), $missing('mail'), null, 'muted'],
            ['forward', __('Forwarders'), $missing('mail'), null, 'muted'],
            ['inbox', 'Webmail', $missing('mail'), null, 'muted'],
        ] : ($mailOn ? [
            ['mail', __('Mailboxes'), trans_choice(':count mailbox|:count mailboxes', $mail->mailboxes_count), route('sites.mail', $site), $mail->status === \App\Enums\MailDomainStatus::Failed ? 'crit' : null],
            ['forward', __('Forwarders'), $mail->forwarders_count ?: __('None'), route('sites.mail', ['site' => $site, 'tab' => 'forwarders']), $mail->forwarders_count ? null : 'muted'],
            ['inbox', 'Webmail', $webmail ? $webmailApp : __('Off'), $webmail, $webmail ? null : 'muted', true],
        ] : [
            ['mail', __('Mailboxes'), __('Email off'), route('sites.mail', $site), 'off'],
            ['forward', __('Forwarders'), __('Email off'), route('sites.mail', $site), 'off'],
            ['inbox', 'Webmail', __('Email off'), route('sites.mail', $site), 'off'],
        ])],
        ['domains', __('Domains and DNS'), 'network', $missing('dns') ? route('sites.domains', $site) : route('sites.dns', $site), [
            $missing('dns') ? ['network', __('DNS records'), $missing('dns'), null, 'muted'] : ($recordsZone
                ? ['network', __('DNS records'), __(':records_count record|:records_count records', ['records_count' => $recordsZone->records_count]), route('sites.dns', $site)]
                : ['network', __('DNS records'), __('Zone not on this server'), route('sites.dns', $site), 'muted']),
            ['globe', __('Subdomains'), $subdomainCount ? __(':subdomain_count subdomain|:subdomain_count subdomains', ['subdomain_count' => $subdomainCount]) : __('None'), route('sites.domains', $site), $subdomainCount ? null : 'muted'],
            ['link', __('Domain aliases'), $site->aliases ? trans_choice(':count name|:count names', count($site->aliases)) : __('None'), route('sites.domains', ['site' => $site, 'tab' => 'aliases']), $site->aliases ? null : 'muted'],
            ['signpost', __('Preferred address'), $site->wwwPair() === null ? __('No www.') : ($site->preferredName() ?? __('Both open')), route('sites.domains', ['site' => $site, 'tab' => 'aliases'])],
            ['corner-up-right', __('Redirects'), $redirectCount ? __(':redirect_count redirect|:redirect_count redirects', ['redirect_count' => $redirectCount]) : __('None'), route('sites.domains', ['site' => $site, 'tab' => 'redirects']), $redirectCount ? null : 'muted'],
        ]],
        ['dev', __('Web server and development'), 'code', null, [
            ['code', __('PHP & web server'), 'PHP '.$site->php_version.' · '.($site->web_server === \App\Models\Site::APACHE ? 'Apache' : 'Nginx'), route('sites.php', $site)],
            ['gauge', __('Cache and speed'), $cache['page'] ? __('Page cache on') : ($cache['browser'] || $cache['gzip'] ? __('Browser cache') : __('Off')), route('sites.cache', $site), $cache['page'] || $cache['browser'] || $cache['gzip'] ? null : 'muted'],
            ...($missing('shell') ? [
                ['package', 'Composer', $missing('shell'), null, 'muted'],
                ['hexagon', 'Node.js', $missing('shell'), null, 'muted'],
            ] : [
                ['package', 'Composer', __('Packages and commands'), route('sites.packages', ['site' => $site, 'tool' => 'composer'])],
                ['hexagon', 'Node.js', $site->node_version ? 'Node.js '.$site->node_version : __('Server default'), route('sites.packages', ['site' => $site, 'tool' => 'node'])],
            ]),
            $missing('ssh') ? ['square-terminal', __('SSH access'), $missing('ssh'), null, 'muted'] : ['square-terminal', __('SSH access'), __(\App\Services\Files\SshAccess::LABELS[$site->systemUser->ssh_access] ?? 'Off'), route('sites.ssh', $site), in_array($site->systemUser->ssh_access, [null, \App\Services\Files\SshAccess::OFF], true) ? 'muted' : null],
            ['clock', __('Scheduled tasks'), $cronJobs ? __(':cron_jobs task|:cron_jobs tasks', ['cron_jobs' => $cronJobs]) : __('None'), route('sites.cron', $site), $cronJobs ? null : 'muted'],
            $laravel ? ['git-branch', __('Git deployment'), $laravel->repository ? $laravel->repositoryName() : __('Not connected'), route('laravel.show', [$laravel, 'section' => 'deployments']), $laravel->repository ? null : 'muted']
                : ['git-branch', __('Git deployment'), $site->gitRepository ? $site->gitRepository->repositoryName() : __('Not connected'), route('sites.git', $site), $site->gitRepository ? null : 'muted'],
            ['file-warning', __('Error pages'), $site->error_pages ? __(':error_pages custom page|:error_pages custom pages', ['error_pages' => count($site->error_pages)]) : __('Default'), route('sites.errors', $site)],
            ...($user->isFullAdmin() ? [['file-cog', __('Web server directives'), filled($site->nginx_directives) || filled($site->apache_directives) ? __('Has custom lines') : __('None'), route('sites.directives', $site), filled($site->nginx_directives) || filled($site->apache_directives) ? null : 'muted']] : []),
            ...($user->isFullAdmin() ? [$missing('ssh') ? ['terminal', __('SSH terminal'), $missing('ssh'), null, 'muted']
                : ($site->systemUser->ssh_access === \App\Services\Files\SshAccess::SHELL
                    ? ['terminal', __('SSH terminal'), __('Shell in the browser'), route('sites.terminal', $site)]
                    : ['terminal', __('SSH terminal'), __('Shell access is off'), route('sites.terminal', $site), 'muted'])] : []),
        ]],
        ['apps', __('Applications'), 'blocks', null, [
            $wordpressTool,
            $laravelTool,
            ...($user->is_admin ? [['download', __('Move from another server'), __('cPanel or Plesk'), route('sites.migrate')]] : []),
        ]],
        ['security', __('SSL and security'), 'shield-check', route('sites.ssl', $site), [
            ['shield-check', __('SSL certificate'), $ssl->label(), route('sites.ssl', $site), $ssl->needsAttention() ? $ssl->tone() : ($httpOnly ? 'warn' : ($site->hasHttps() ? 'ok' : null))],
            ...($missing('security') ? [
                ['shield', 'WAF', $missing('security'), null, 'muted'],
                ['scan-search', __('Security scan'), $missing('security'), null, 'muted'],
                ['folder-lock', __('Password-protected folders'), $missing('security'), null, 'muted'],
            ] : [
                ['shield', 'WAF', ! $wafInstalled ? __('Not installed') : ($site->waf_mode ? \App\Services\Security\Waf::MODES[$site->waf_mode] : __('Server setting')), route('sites.waf', $site), $wafInstalled ? null : 'muted'],
                ['scan-search', __('Security scan'), $openFindings ? __(':open_findings open finding|:open_findings open findings', ['open_findings' => $openFindings]) : ($scanned ? __('No problems') : __('Not scanned')), route('sites.scan', $site), $openFindings ? 'warn' : ($scanned ? 'ok' : 'muted')],
                ['folder-lock', __('Password-protected folders'), $protectedDirs ? __(':protected_dirs folder|:protected_dirs folders', ['protected_dirs' => $protectedDirs]) : __('None'), route('sites.protect', $site), $protectedDirs ? null : 'muted'],
            ]),
        ]],
        ['backups', __('Backups, logs and statistics'), 'archive', null, [
            $missing('backups') ? ['archive-restore', __('Backups'), $missing('backups'), null, 'muted'] : ['archive-restore', __('Backups'), $lastBackup ? __('Last: :text', ['text' => $backupText]) : __('None yet'), route('sites.backups', $site), $lastBackup ? 'ok' : 'muted'],
            ['file-text', __('Logs'), __('Access & errors'), route('sites.logs', $site)],
            ['chart-column', __('Statistics'), $monthStats['visitors'] ? __(':visitors visitors this month', ['visitors' => \App\Support\Num::format($monthStats['visitors'], 0)]) : __('No visits this month'), route('sites.stats', $site), $monthStats['visitors'] ? null : 'muted'],
        ]],
    ];
    $dot = ['ok' => 'bg-ok', 'warn' => 'bg-warn', 'crit' => 'bg-crit'];
@endphp
<div class="space-y-6">
    {{-- 代理处理站点期间持续刷新。 --}}
    @if ($site->status->isBusy())
        <div wire:poll.2s="refreshStatus" hidden></div>
    @elseif ($ssl->isBusy())
        <div wire:poll.3s hidden></div>
    @endif

    <x-site-header :site="$site" active="overview">
        <x-slot:menu>
            <div class="relative" x-data="{ open: false }">
                <button type="button" @click="open = !open" class="grid size-9 place-items-center rounded-md border border-line bg-surface text-muted hover:bg-surface-2 hover:text-fg" aria-label="{{ __('More actions') }}"><x-icon name="ellipsis-vertical" /></button>
                <div x-show="open" x-cloak @click.outside="open = false" class="absolute top-full right-0 z-20 mt-1 w-52 rounded-lg border border-line bg-surface py-1 text-[13.5px] shadow-lg">
                    <button type="button" wire:click="openRename" @click="open = false" @disabled($site->status->isBusy())
                            class="w-full px-3 py-2 text-left hover:bg-surface-2 disabled:opacity-40">{{ __('Change domain') }}</button>
                    <button type="button" wire:click="openDelete" @click="open = false" @disabled($site->status->isBusy())
                            class="w-full px-3 py-2 text-left text-crit hover:bg-surface-2 disabled:opacity-40">{{ __('Delete site') }}</button>
                </div>
            </div>
        </x-slot:menu>
    </x-site-header>

    @if ($site->customerSuspended())
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-warn"></span>
            <x-icon name="circle-pause" class="text-warn" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('The site is suspended: visitors see the "out of service" page.') }}</p>
                <p class="mt-0.5 text-[13px] text-muted">{{ $user->is_admin ? __('The customer\'s account was suspended') : __('Your account was suspended') }}{{ $owner?->suspend_reason ? ': '.$owner->suspend_reason : '' }}. {{ __('Files, mail and databases are kept.') }}</p>
            </div>
            @if ($user->is_admin && $owner !== null)
                <a href="{{ route('customers.show', $owner) }}" wire:navigate class="flex h-8 items-center rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">{{ __('Go to the customer') }}</a>
            @endif
        </div>
    @endif

    {{-- 修改域名：进行中、已完成（含回退方式）或失败 --}}
    @if ($rename && ($rename->isRunning() || $renameUndo || ($rename->status === 'failed' && $rename->finished_at?->gt(now()->subDay()))))
        @php
            $renameTone = $rename->isRunning() ? 'info' : ($rename->status === 'failed' ? 'crit' : 'ok');
            $renameAttention = collect($rename->notes ?? [])->map(fn ($n) => \App\Services\Sites\SiteRenames::noteText($n))->filter(fn ($t) => $t[1])->count();
        @endphp
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-{{ $renameTone }}"></span>
            <x-icon :name="$rename->isRunning() ? 'loader-circle' : ($rename->status === 'failed' ? 'triangle-alert' : 'circle-check')" class="text-{{ $renameTone }} {{ $rename->isRunning() ? 'animate-spin' : '' }}" />
            <div class="min-w-0 flex-1 basis-60">
                <p class="font-medium">
                    @if ($rename->isRunning())
                        <x-t text="Changing domain: :from → :to"><x-slot:from><span class="font-mono">{{ $rename->from_domain }}</span></x-slot:from><x-slot:to><span class="font-mono">{{ $rename->to_domain }}</span></x-slot:to></x-t>
                    @elseif ($rename->status === 'failed')
                        {{ __('The domain could not be changed; the site keeps running under its old name.') }}
                    @else
                        <x-t text="Domain changed: :from → :to"><x-slot:from><span class="font-mono">{{ $rename->from_domain }}</span></x-slot:from><x-slot:to><span class="font-mono">{{ $rename->to_domain }}</span></x-slot:to></x-t>
                    @endif
                </p>
                <p class="mt-0.5 text-[13px] break-words text-muted">
                    @if ($rename->isRunning())
                        {{ ($rename->options['backup'] ?? false) && $rename->backup_id === null ? __('The site is being backed up first; then it moves to its new name.') : __('The site opens under its new name in a few seconds.') }}
                    @elseif ($rename->status === 'failed')
                        {{ $rename->error }}
                    @else
                        {{ $renameAttention ? trans_choice(':count item needs your attention.|:count items need your attention.', $renameAttention) : __('Everything moved to the new name.') }}
                        {{ __('You can go back to the old name until :date.', ['date' => \App\Support\When::date($renameUndo)]) }}
                    @endif
                </p>
            </div>
            <button type="button" wire:click="$set('renameDetails', true)" class="flex h-8 items-center rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">{{ __('Details') }}</button>
            @if ($renameUndo && ! $rename->isRunning())
                <button type="button" wire:click="undoRename({{ $rename->id }})" wire:confirm="{{ __('Move the site back to :from?', ['from' => $rename->from_domain]) }}" @disabled($site->status->isBusy())
                        class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2 disabled:opacity-40">
                    <x-icon name="undo-2" class="size-3.5" />{{ __('Go back to the old name') }}
                </button>
            @endif
        </div>
    @endif

    @if ($backingUp)
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-info"></span>
            <x-icon name="archive" class="text-info" />
            <p class="min-w-0 flex-1">{{ __('Backing up the site before deleting it. The site is deleted once the backup is done.') }}</p>
        </div>
    @endif

    @if ($site->status === \App\Enums\SiteStatus::Failed)
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-crit"></span>
            <x-icon name="triangle-alert" class="text-crit" />
            @if ($site->failed_action === \App\Models\Site::FAILED_DELETE)
                <div class="min-w-0 flex-1 basis-56">
                    <p class="font-medium">{{ __('The site could not be deleted. You can start the deletion again.') }}</p>
                    <p class="mt-0.5 font-mono text-[12.5px] break-words text-muted">{{ $site->last_error }}</p>
                </div>
                <button type="button" wire:click="openDelete" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] text-crit hover:bg-surface-2">
                    <x-icon name="refresh-cw" class="size-3.5" />{{ __('Retry deletion') }}
                </button>
            @else
                <div class="min-w-0 flex-1">
                    <p class="font-medium">{{ __('The last operation on the server could not be completed. The previous settings were restored.') }}</p>
                    <p class="mt-0.5 font-mono text-[12.5px] break-words text-muted">{{ $site->last_error }}</p>
                </div>
                <button type="button" wire:click="retry" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">
                    <x-icon name="refresh-cw" class="size-3.5" />{{ __('Try again') }}
                </button>
            @endif
        </div>
    @endif

    {{-- 需要关注的事项 --}}
    @if ($ssl->needsAttention() || $httpOnly)
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 {{ $ssl->tone() === 'crit' ? 'bg-crit' : 'bg-warn' }}"></span>
            <x-icon name="shield-alert" class="{{ $ssl->tone() === 'crit' ? 'text-crit' : 'text-warn' }}" />
            <div class="min-w-0 flex-1 basis-60">
                @if ($ssl->needsAttention())
                    <p class="font-medium">{{ __('SSL certificate: :state', ['state' => $ssl->label()]) }}</p>
                    <p class="mt-0.5 text-[13px] text-muted">{{ __('The certificate page shows why and how to fix it.') }}</p>
                @else
                    <p class="font-medium">{{ __('The site opens over http only') }}</p>
                    <p class="mt-0.5 text-[13px] text-muted">
                        @if ($site->pendingCertificate()?->status === \App\Enums\CertificateStatus::WaitingDns)
                            {{ __('DNS does not point to this server yet; the Let\'s Encrypt certificate is issued by itself once it does.') }}
                        @else
                            {{ __('With a free Let\'s Encrypt certificate, browsers stop showing the "not secure" warning.') }}
                        @endif
                    </p>
                @endif
            </div>
            <a href="{{ route('sites.ssl', $site) }}" wire:navigate class="flex h-8 items-center gap-2 rounded-md bg-accent px-3 text-[13px] font-medium text-accent-fg hover:brightness-110">{{ $ssl->needsAttention() ? __('Check the certificate') : __('Get a certificate') }}</a>
        </div>
    @endif

    @if ($site->status === \App\Enums\SiteStatus::Active)
        <livewire:sites.site-uptime :site-id="$site->id" :key="'uptime-'.$site->id" />
    @endif

    {{-- 概览 --}}
    @php $backupCell = $user->allows('backups') ? route('sites.backups', $site) : null; @endphp
    <section class="grid grid-cols-2 overflow-hidden rounded-xl border border-line bg-surface text-[13px] xl:grid-cols-4 [&>*]:min-w-0 [&>*]:border-line [&>*]:p-4 [&>*:nth-child(odd)]:border-r max-xl:[&>*:nth-child(-n+2)]:border-b xl:[&>*:not(:last-child)]:border-r">
        <a href="{{ route('sites.php', $site) }}" wire:navigate class="block hover:bg-surface-2/60">
            <p class="flex items-center gap-1.5 text-2xs font-medium tracking-[.06em] text-muted uppercase"><x-icon name="server" class="size-3.5" />{{ __('Web server') }}</p>
            <p class="mt-2 text-[15px] font-semibold">PHP {{ $site->php_version }} <span class="font-normal text-muted">· {{ $site->web_server === \App\Models\Site::APACHE ? 'Nginx + Apache' : 'Nginx' }}</span></p>
            <p class="mt-0.5 truncate text-2xs text-muted">{{ __('PHP-FPM, a pool just for this site') }}</p>
        </a>
        <a href="{{ route('sites.ssl', $site) }}" wire:navigate class="block hover:bg-surface-2/60">
            <p class="flex items-center gap-1.5 text-2xs font-medium tracking-[.06em] text-muted uppercase"><x-icon name="lock" class="size-3.5" />SSL</p>
            <p class="mt-2"><x-status-badge :status="$ssl" /></p>
            <p class="mt-1 truncate text-2xs text-muted">
                @if ($certificate?->isInstalled())
                    {{ __(':certificate · until :not_after', ['certificate' => $certificate->issuerLabel(), 'not_after' => \App\Support\When::date($certificate->not_after)]) }}
                @elseif ($site->pendingCertificate()?->status === \App\Enums\CertificateStatus::WaitingDns)
                    {{ __('DNS does not point to this server yet') }}
                @else
                    {{ __('For now the site opens over http only') }}
                @endif
            </p>
        </a>
        <a href="{{ route('sites.disk', $site) }}" wire:navigate class="block hover:bg-surface-2/60">
            <p class="flex items-center gap-1.5 text-2xs font-medium tracking-[.06em] text-muted uppercase"><x-icon name="hard-drive" class="size-3.5" />{{ __('Disk') }}</p>
            <p class="num mt-2 text-[15px] font-semibold">{{ $site->disk_bytes === null ? __('Not measured') : \App\Support\Bytes::format($diskTotal) }}</p>
            <p class="mt-0.5 truncate text-2xs text-muted">{{ __('Files, email and databases') }}</p>
        </a>
        <{{ $backupCell ? 'a' : 'div' }} @if ($backupCell) href="{{ $backupCell }}" wire:navigate @endif class="block hover:bg-surface-2/60">
            <p class="flex items-center gap-1.5 text-2xs font-medium tracking-[.06em] text-muted uppercase"><x-icon name="archive" class="size-3.5" />{{ __('Last backup') }}</p>
            <p class="num mt-2 text-[15px] font-semibold">{{ $backupText }}</p>
            <p class="mt-0.5 truncate text-2xs text-muted">{{ $lastBackup ? ($lastBackup->backup->scope === 'server' ? __('With the whole-server backup') : __('Site backup')).' · '.\App\Support\Bytes::format($lastBackup->size) : ($owner?->package && ! $owner->package->allows('backups') ? __('The plan does not include backups') : __('Included in scheduled backups')) }}</p>
        </{{ $backupCell ? 'a' : 'div' }}>
    </section>

    {{-- 工具 --}}
    <div x-data="{ q: '' }" class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-[15px] font-semibold">{{ __('Site tools') }}</h2>
            <label class="relative w-full sm:w-64">
                <span class="sr-only">{{ __('Search tools') }}</span>
                <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
                <input x-model="q" type="search" placeholder="{{ __('Search tools') }}" class="h-9 w-full rounded-md border border-line bg-surface pr-3 pl-9 text-[13.5px] outline-none focus:border-accent">
            </label>
        </div>
        <div class="gap-4 lg:columns-2">
            @foreach ($groups as [$key, $group, $groupIcon, $groupLink, $tools])
                <section class="mb-4 min-w-0 break-inside-avoid rounded-xl border border-line bg-surface"
                         x-show="!q || @js(mb_strtolower($group.' '.collect($tools)->pluck(1)->join(' '))).includes(q.toLowerCase())">
                    <div class="flex h-12 items-center gap-2.5 border-b border-line px-4">
                        <x-icon :name="$groupIcon" class="text-muted" />
                        <h3 class="text-[14px] font-semibold">{{ $group }}</h3>
                        @if ($groupLink)
                            <a href="{{ $groupLink }}" wire:navigate class="ml-auto flex items-center gap-1 text-[13px] text-accent hover:underline">{{ __('All') }}<x-icon name="chevron-right" class="size-3.5" /></a>
                        @endif
                    </div>
                    @if ($key === 'mail' && ! $mailOn && ! $missing('mail'))
                        <div class="flex flex-wrap items-center gap-3 border-b border-line bg-surface-2/50 px-4 py-3 text-[13px]">
                            <p class="min-w-0 flex-1 basis-52 text-muted"><x-t text="Email is off for this domain. Once it is on, mailboxes such as :address are created here."><x-slot:address><span class="font-mono text-fg">info{{ '@'.$site->domain }}</span></x-slot:address></x-t></p>
                            <a href="{{ route('sites.mail', $site) }}" wire:navigate class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] font-medium hover:bg-surface-2"><x-icon name="mail" class="size-3.5" />{{ __('Turn on email') }}</a>
                        </div>
                    @endif
                    <ul class="grid grid-cols-1 gap-1 p-2 sm:grid-cols-2">
                        @foreach ($tools as $tool)
                            @php [$icon, $name, $state, $link, $tone, $external, $hint] = $tool + [3 => null, 4 => null, 5 => false, 6 => null]; @endphp
                            <li class="min-w-0" x-show="!q || @js(mb_strtolower($group.' '.$name)).includes(q.toLowerCase())">
                                <{{ $link ? 'a' : 'div' }} @if ($link) href="{{ $link }}" @if ($external) target="_blank" rel="noopener" @else wire:navigate @endif @endif
                                    class="group flex items-center gap-3 rounded-lg p-2 {{ $link ? 'hover:bg-surface-2' : '' }} {{ $tone === 'off' || ! $link ? 'opacity-60' : '' }}">
                                    <span class="grid size-9 shrink-0 place-items-center rounded-lg border border-line bg-surface-2/60 text-fg {{ $link ? 'group-hover:border-accent/40 group-hover:text-accent' : '' }}"><x-icon :name="$icon" /></span>
                                    <span class="min-w-0 flex-1">
                                        <span class="flex items-center gap-1.5 text-[13.5px] font-medium"><span class="truncate">{{ $name }}</span>@if ($external)<x-icon name="external-link" class="size-3 text-muted" />@endif</span>
                                        <span class="flex items-center gap-1.5 text-2xs {{ in_array($tone, ['warn', 'crit'], true) ? 'text-'.$tone : 'text-muted' }}">
                                            @isset($dot[$tone])<i class="size-1.5 shrink-0 rounded-full {{ $dot[$tone] }}"></i>@endisset<span class="truncate {{ $hint ? 'font-mono' : '' }}" @if ($hint) title="{{ $hint }}" @endif>{{ $state }}</span>
                                        </span>
                                    </span>
                                </{{ $link ? 'a' : 'div' }}>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
    </div>

    {{-- 修改域名 --}}
    <x-modal :title="__('Change domain')" show="renaming" size="max-w-3xl">
        <form wire:submit="rename">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Change domain') }}</h2>
            <div class="grid items-start gap-x-4 gap-y-1.5 p-5 text-[13.5px] sm:grid-cols-[9rem_minmax(0,1fr)]">
                <span class="sm:pt-2">{{ __('Current name') }}</span>
                <p class="font-mono text-[13px] sm:pt-2">{{ $site->domain }}</p>

                <label for="rename-domain" class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('New domain') }}</label>
                <div>
                    <input id="rename-domain" wire:model.live.debounce.400ms="newDomain" required spellcheck="false" autocomplete="off" placeholder="{{ __('example.com') }}"
                           class="h-9 w-full rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('newDomain') || $renameError ? 'border-crit' : 'border-line' }}">
                    @error('newDomain')
                        <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                    @else
                        @if ($renameError)
                            <p class="mt-1.5 text-[13px] text-crit">{{ $renameError }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('Another domain (example.com) or a subdomain of a domain on this server (updates.example.com).') }}</p>
                        @endif
                    @enderror
                    @if (! str_starts_with($newDomain, 'www.'))
                        <label class="mt-2 flex items-center gap-2 text-[13px]">
                            <input type="checkbox" wire:model.live="renameWww" class="size-4 shrink-0 accent-accent">
                            <span><x-t text="Also serve :name"><x-slot:name><span class="font-mono">www.{{ $newDomain !== '' ? $newDomain : __('new-name') }}</span></x-slot:name></x-t></span>
                        </label>
                    @endif
                </div>

                <span class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Old name') }}</span>
                <div class="space-y-2" role="radiogroup">
                    @foreach ([
                        \App\Models\SiteRename::OLD_REDIRECT => [__('Redirect to the new name (301)'), __('Visitors and search engines go to the new address; path and query are kept.')],
                        \App\Models\SiteRename::OLD_ALIAS => [__('Keep opening the site'), __('Becomes a domain alias. Safest for apps and API clients that call the old address.')],
                        \App\Models\SiteRename::OLD_NONE => [__('Remove it'), __('The old name no longer opens this site.')],
                    ] as $mode => [$name, $hint])
                        <label class="flex cursor-pointer items-start gap-2.5 rounded-md border px-3 py-2 {{ $renameOld === $mode ? 'border-accent bg-accent-soft/40' : 'border-line hover:bg-surface-2' }}">
                            <input type="radio" wire:model.live="renameOld" value="{{ $mode }}" class="mt-0.5 size-4 shrink-0 accent-accent">
                            <span><span class="font-medium">{{ $name }}</span><span class="block text-2xs text-muted">{{ $hint }}</span></span>
                        </label>
                    @endforeach
                    @error('renameOld') <p class="text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>

                <span class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Backup') }}</span>
                <div class="text-[13px] sm:pt-2">
                    @if ($renameNoRoom !== null)
                        <p class="text-warn">{{ $renameNoRoom }} {{ __('The change is made without a backup.') }}</p>
                    @elseif (auth()->user()->is_admin)
                        <label class="flex items-start gap-2">
                            <input type="checkbox" wire:model.live="renameBackup" class="mt-0.5 size-4 shrink-0 accent-accent">
                            <span>{{ __('Back up the site first') }}<span class="block text-2xs text-muted">{{ __('Files, databases, mail and DNS. If the backup fails, nothing changes.') }}</span></span>
                        </label>
                    @else
                        <p class="text-muted">{{ __('The site is backed up first; if the backup fails, nothing changes.') }}</p>
                    @endif
                </div>
            </div>

            @if ($renamePlan)
                @php
                    $p = $renamePlan;
                    $ip = implode(', ', $p['addresses']) ?: __('this server');
                    $mono = fn ($v) => '<span class="font-mono">'.e($v).'</span>';
                @endphp
                <div class="mx-5 mb-1 rounded-lg border border-line bg-surface-2/50 px-4 py-3">
                    <p class="text-2xs font-medium tracking-[.06em] text-muted uppercase">{{ __('What will happen') }}</p>
                    <ul class="mt-2 space-y-1.5 text-[13px]">
                        <li class="flex gap-2"><x-icon name="folder" class="mt-0.5 shrink-0 text-muted" /><span>{!! __('The folder :from becomes :to; the old path stays as a link to the new folder and file permissions do not change.', ['from' => $mono($p['folder_from']), 'to' => $mono($p['folder_to'])]) !!}</span></li>
                        <li class="flex gap-2"><x-icon name="user" class="mt-0.5 shrink-0 text-muted" /><span>{!! __('The system account :account stays the same; databases, SSH keys and quota belong to it.', ['account' => $mono($p['account'])]) !!}</span></li>
                        <li class="flex gap-2"><x-icon name="server" class="mt-0.5 shrink-0 text-muted" /><span>{{ __('Nginx and PHP-FPM are written under the new name and reloaded once. If any step fails, everything goes back as it was.') }}</span></li>
                        <li class="flex gap-2"><x-icon name="network" class="mt-0.5 shrink-0 text-muted" /><span>
                            @if ($p['dns']['kind'] === 'parent')
                                {!! __('A :label record is added to the :zone zone (this server\'s address).', ['zone' => $mono($p['dns']['zone']), 'label' => $mono($p['dns']['label'])]) !!}
                            @elseif ($p['dns']['kind'] === 'own')
                                {!! __('The :zone zone is on this server; it is linked to the site.', ['zone' => $mono($p['dns']['zone'])]) !!}
                            @else
                                {!! __('A DNS zone is created for :zone. If DNS is hosted elsewhere (registrar, Cloudflare), point the A record to :ip.', ['zone' => $mono($p['dns']['zone']), 'ip' => $mono($ip)]) !!}
                            @endif
                        </span></li>
                        <li class="flex gap-2"><x-icon name="shield-check" class="mt-0.5 shrink-0 {{ in_array($p['certificate'], ['keep', 'issue'], true) ? 'text-ok' : 'text-warn' }}" /><span>
                            @switch($p['certificate'])
                                @case('keep') {{ __('The current certificate also covers the new name; HTTPS is not interrupted.') }} @break
                                @case('issue') {!! __(':to points to this server: a Let\'s Encrypt certificate is issued before the change, so HTTPS is not interrupted.', ['to' => $mono($p['to'])]) !!} @break
                                @case('later') {!! __(':to does not point to this server yet (:found). The site first opens under the new name over http; the certificate is issued automatically once DNS arrives. For a seamless switch, point DNS first.', ['to' => $mono($p['to']), 'found' => e($p['pointing']['found'] === [] ? __('no records') : implode(', ', $p['pointing']['found']))]) !!} @break
                                @default {{ __('The site has no certificate; the new name opens over http.') }}
                            @endswitch
                        </span></li>
                        @if ($p['laravel'] || $p['wordpress'])
                            <li class="flex gap-2"><x-icon name="file-cog" class="mt-0.5 shrink-0 text-muted" /><span>{{ $p['wordpress'] ? __('Addresses in wp-config.php and the WordPress database are changed to the new name.') : __('The addresses (APP_URL) and folder path in .env are updated and the configuration cache is rebuilt.') }}</span></li>
                        @else
                            <li class="flex gap-2"><x-icon name="file-cog" class="mt-0.5 shrink-0 text-muted" /><span>{{ __('The old address and folder path in settings files (.env, config.php…) are updated.') }}</span></li>
                        @endif
                        @if ($p['workers'] || $p['redis'] || $p['cron'] || $p['ftp'])
                            <li class="flex gap-2"><x-icon name="refresh-cw" class="mt-0.5 shrink-0 text-muted" /><span>{{ __('Restarted under the new name:') }} {{ collect([$p['workers'] ? trans_choice(':count queue worker/process|:count queue workers/processes', $p['workers']) : null, $p['redis'] ? 'Redis' : null, $p['cron'] ? trans_choice(':count scheduled task|:count scheduled tasks', $p['cron']) : null, $p['ftp'] ? trans_choice(':count SFTP account|:count SFTP accounts', $p['ftp']) : null])->filter()->implode(', ') }}</span></li>
                        @endif
                        @if ($p['subdomains'])
                            <li class="flex gap-2"><x-icon name="globe" class="mt-0.5 shrink-0 text-muted" /><span>{!! __('Subdomains move too: :names', ['names' => collect($p['subdomains'])->map($mono)->implode(', ')]) !!}</span></li>
                        @endif
                        @if ($p['mail'])
                            <li class="flex gap-2"><x-icon name="mail" class="mt-0.5 shrink-0 text-muted" /><span>{!! $p['mail']['moves'] ? __('Mail (no mailboxes) moves to the new name.') : trans_choice(':count mailbox stays on :from and keeps receiving mail.|:count mailboxes stay on :from and keep receiving mail.', $p['mail']['mailboxes'], ['from' => $mono($p['from'])]) !!}</span></li>
                        @endif
                        <li class="flex gap-2"><x-icon name="undo-2" class="mt-0.5 shrink-0 text-muted" /><span>{{ __('For :days days you can go back to the old name with one click.', ['days' => \App\Models\SiteRename::UNDO_DAYS]) }}</span></li>
                    </ul>
                </div>
            @endif
            <div class="mt-4 flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('renaming', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" @disabled(! $renamePlan) class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:cursor-not-allowed disabled:opacity-40">{{ __('Change domain') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 最近的域名变更：所做的事及其日志 --}}
    @if ($rename)
        <x-modal :title="__('Domain change')" show="renameDetails" size="max-w-3xl">
            <div>
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold"><span class="truncate"><x-t text="Domain change: :from → :to"><x-slot:from><span class="font-mono">{{ $rename->from_domain }}</span></x-slot:from><x-slot:to><span class="font-mono">{{ $rename->to_domain }}</span></x-slot:to></x-t></span></h2>
                <div class="space-y-2 p-5 text-[13px]">
                    @if ($rename->error)
                        <p class="flex gap-2 text-crit"><x-icon name="triangle-alert" class="mt-0.5 shrink-0" />{{ $rename->error }}</p>
                    @endif
                    @foreach ($rename->notes ?? [] as $n)
                        @php [$text, $look] = \App\Services\Sites\SiteRenames::noteText($n); @endphp
                        <p class="flex gap-2 {{ $look ? 'text-warn' : '' }}"><x-icon :name="$look ? 'info' : 'check'" class="mt-0.5 shrink-0 {{ $look ? '' : 'text-ok' }}" />{{ $text }}</p>
                    @endforeach
                    @if ($rename->backup_id)
                        <p class="flex gap-2"><x-icon name="archive" class="mt-0.5 shrink-0 text-muted" />{{ __('The backup taken before the change is in Backups.') }}</p>
                    @endif
                    <x-run-log :run="$rename->run" class="h-56" />
                </div>
                <div class="flex justify-end border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('renameDetails', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
                </div>
            </div>
        </x-modal>
    @endif

    {{-- 删除确认 --}}
    <x-modal :title="__('Delete site')" show="deleting" size="max-w-md">
        <form wire:submit="delete" class="p-5 text-[13.5px]">
            <p class="font-semibold"><x-t text="Delete :domain?"><x-slot:domain><span class="font-mono">{{ $site->domain }}</span></x-slot:domain></x-t></p>
            <p class="mt-1 text-[13px] text-muted"><x-t text="The Nginx and PHP-FPM settings and all files in :document_root are deleted."><x-slot:document_root><span class="font-mono">{{ $site->document_root ? dirname($site->document_root) : __('site folder') }}</span></x-slot:document_root></x-t></p>
            @if ($accountGone && $noRoom === null)
                <p class="mt-3 rounded-md bg-warn-soft px-3 py-2 text-[13px] text-warn"><x-t text="The system account (:user) is not on the server. The backup will have no files; databases, email, DNS and certificates are backed up."><x-slot:user><span class="font-mono">{{ $site->systemUser->name }}</span></x-slot:user></x-t></p>
            @endif
            @if ($noRoom !== null)
                <p class="mt-3 rounded-md bg-warn-soft px-3 py-2 text-[13px] text-warn">{{ $noRoom }} {{ __('The site is deleted without a backup and cannot be brought back.') }}</p>
            @elseif (auth()->user()->is_admin)
                <label class="mt-3 flex items-start gap-2 text-[13px]">
                    <input type="checkbox" wire:model.live="backup" class="mt-0.5 size-4 shrink-0 accent-accent">
                    <span>{{ __('Take a backup before deleting') }}<span class="block text-[12.5px] text-muted">{{ $backup ? ($accountGone ? __('Databases, email and DNS are kept in Backups for :days days and can be restored from there.', ['days' => $deleteDays]) : __('Files, databases, email and DNS are kept in Backups for :days days and can be restored from there.', ['days' => $deleteDays])) : __('Without a backup the site cannot be brought back.') }}</span></span>
                </label>
            @else
                <p class="mt-3 text-[13px] text-muted">{{ __('The site is backed up before it is deleted and the backup is kept in Backups for :days days.', ['days' => $deleteDays]) }}</p>
            @endif
            @if ($otherSites === 0)
                <label class="mt-3 flex items-center gap-2 text-[13px]">
                    <input type="checkbox" wire:model="removeUser" class="size-4 accent-accent">
                    <span>{{ __('Also delete the system user') }} (<span class="font-mono">{{ $site->systemUser->name }}</span>)</span>
                </label>
            @endif
            @if ($zone)
                <label class="mt-3 flex items-center gap-2 text-[13px]">
                    <input type="checkbox" wire:model="removeZone" class="size-4 accent-accent">
                    <span>{{ __('Also delete the DNS zone (:records_count records)', ['records_count' => $zone->records_count]) }}</span>
                </label>
            @endif
            @if ($mail && $mail->status !== \App\Enums\MailDomainStatus::Deleting)
                <label class="mt-3 flex items-center gap-2 text-[13px]">
                    <input type="checkbox" wire:model="removeMail" class="size-4 accent-accent">
                    <span>{{ __('Also turn off email (:mailboxes_count mailboxes and their mail are deleted)', ['mailboxes_count' => $mail->mailboxes_count]) }}</span>
                </label>
            @endif
            @if ($databases > 0)
                <label class="mt-3 flex items-center gap-2 text-[13px]">
                    <input type="checkbox" wire:model="removeDatabases" class="size-4 accent-accent">
                    <span>{{ __('Also delete the databases (:databases databases; backed up first)', ['databases' => $databases]) }}</span>
                </label>
            @endif
            <label for="confirmDomain" class="mt-4 block text-[13px]">{{ __('Type the domain to confirm') }}</label>
            <input id="confirmDomain" wire:model.live="confirmDomain" autocomplete="off" spellcheck="false" placeholder="{{ $site->domain }}"
                   class="mt-1.5 h-9 w-full rounded-md border border-line bg-surface px-3 font-mono text-[13px] outline-none focus:border-crit">
            @error('confirmDomain') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('deleting', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" @disabled($confirmDomain !== $site->domain) class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit disabled:cursor-not-allowed disabled:opacity-40">{{ __('Delete site') }}</button>
            </div>
        </form>
    </x-modal>
</div>
