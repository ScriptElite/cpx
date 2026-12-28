<?php

namespace App\Livewire\Sites;

use App\Enums\SiteStatus;
use App\Jobs\DeleteSite;
use App\Jobs\ProvisionSite;
use App\Livewire\Attributes\ForCustomers;
use App\Models\BackupItem;
use App\Models\CronJob;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\FtpAccount;
use App\Models\MailDomain;
use App\Models\ProtectedDirectory;
use App\Models\SecurityFinding;
use App\Models\SecurityScan;
use App\Models\Site;
use App\Models\SiteRename;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\Backups;
use App\Services\Backups\BackupSettings;
use App\Services\Components\Components;
use App\Services\Dns\Zones;
use App\Services\Mail\MailSettings;
use App\Services\Sites\SiteRenames;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Json;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteShow extends Component
{
    public int $siteId;

    public bool $deleting = false;

    public string $confirmDomain = '';

    public bool $removeUser = true;

    public bool $removeZone = true;

    public bool $removeMail = true;

    public bool $removeDatabases = true;

    /** 先备份站点（管理员可以跳过）。 */
    public bool $backup = true;

    /** 删除前的备份无法放入磁盘的原因，或 null。 */
    public ?string $noRoom = null;

    /** 站点的系统账户已不在服务器上。 */
    public bool $accountGone = false;

    /** 保留下来，以便在站点消失后找到其备份。 */
    public string $domain = '';

    /** 本页面何时请求了带备份的删除。 */
    public ?string $backupSince = null;

    /** 更改域名：对话框已打开。 */
    public bool $renaming = false;

    public string $newDomain = '';

    /** 为新名称同时创建其 www. 名称。 */
    public bool $renameWww = true;

    /** 旧名称的处理方式：SiteRename::OLD_*。 */
    public string $renameOld = SiteRename::OLD_REDIRECT;

    /** 先备份站点。 */
    public bool $renameBackup = true;

    /** 备份无法放入磁盘的原因，或 null。 */
    public ?string $renameNoRoom = null;

    /** 显示最近一次重命名的详细信息。 */
    public bool $renameDetails = false;

    /**
     * 接收 id 而非绑定的模型：Livewire 会在每次更新时重新运行页面的
     * 路由中间件，而隐式绑定会把轮询一个刚被删除的站点变成 404，
     * 而不是重定向。
     */
    public function mount(int $site): void
    {
        $found = Site::visibleTo(auth()->user())->findOrFail($site);
        $this->siteId = $found->id;
        $this->domain = $found->domain;
    }

    /**
     * 在代理客户端处理站点期间轮询。删除完成后站点即不存在，
     * 页面会返回列表。
     */
    public function refreshStatus(): void
    {
        if ($this->site() === null) {
            $item = $this->deleteBackup();
            $days = app(BackupSettings::class)->schedule()['delete_days'];
            session()->flash('toast', $item === null ? __('Site deleted.') : [
                'message' => isset($item->skipped['files']) && $this->accountGone
                    ? __('Site deleted. Its system account was not on the server, so no files were backed up; the backup of the rest is kept in Backups for :days days.', ['days' => $days])
                    : __('Site deleted. Its backup is kept in Backups for :days days.', ['days' => $days]),
                'undo' => ['name' => 'sites.site-index', 'method' => 'restoreDeleted', 'args' => [$item->id]],
            ]);
            $this->redirectRoute('sites.index', navigate: true);
        }
    }

    public function retry(): void
    {
        $site = $this->site();
        // 未完成的删除会从其对话框重新开始。
        if ($site === null || $site->status !== SiteStatus::Failed || $site->failed_action === Site::FAILED_DELETE) {
            return;
        }
        $site->update(['status' => SiteStatus::Provisioning, 'last_error' => null]);
        ProvisionSite::dispatch($site);
    }

    public function openDelete(): void
    {
        $this->reset('confirmDomain', 'removeUser', 'removeZone', 'removeMail', 'removeDatabases', 'backup');
        $site = $this->site();
        $this->noRoom = $site ? app(Backups::class)->noRoomBeforeDelete($site) : null;
        $this->accountGone = $site !== null && app(Backups::class)->accountGone($site);
        $this->backup = $this->noRoom === null;
        $this->deleting = true;
    }

    public function delete(): void
    {
        $site = $this->site();
        if ($site === null || $site->status === SiteStatus::Deleting) {
            return;
        }
        if ($this->confirmDomain !== $site->domain) {
            $this->addError('confirmDomain', __('Type the domain exactly.'));

            return;
        }

        // 客户不能跳过备份；只有磁盘已满时才可跳过。
        $backup = $this->noRoom === null && ($this->backup || ! auth()->user()->is_admin);
        $this->backupSince = $backup ? now()->toIso8601String() : null;
        $site->update(['status' => SiteStatus::Deleting]);
        DeleteSite::dispatch($site, removeUser: $this->removeUser, removeZone: $this->removeZone, removeMail: $this->removeMail, removeDatabases: $this->removeDatabases,
            backup: $backup, userId: auth()->id());
        $this->deleting = false;
    }

    public function openRename(): void
    {
        $site = $this->site();
        if ($site === null) {
            return;
        }
        if ($why = app(SiteRenames::class)->refusal(auth()->user(), $site)) {
            $this->dispatch('toast', message: $why);

            return;
        }
        $this->resetErrorBag();
        $this->newDomain = '';
        $this->renameWww = $site->wwwPair() !== null;
        $this->renameOld = SiteRename::OLD_REDIRECT;
        $this->renameNoRoom = app(Backups::class)->noRoomBeforeDelete($site);
        $this->renameBackup = $this->renameNoRoom === null;
        $this->renaming = true;
    }

    public function updatedNewDomain(): void
    {
        $this->newDomain = strtolower(trim($this->newDomain));
        $this->resetErrorBag('newDomain');
        $site = $this->site();
        if ($site !== null && $this->newDomain !== '') {
            $this->renameWww = app(SiteRenames::class)->suggestWww($site, $this->newDomain);
        }
    }

    public function rename(): void
    {
        $site = $this->site();
        if ($site === null) {
            return;
        }
        $renames = app(SiteRenames::class);
        $user = auth()->user();
        $name = strtolower(trim($this->newDomain));
        if ($why = $renames->refusal($user, $site)) {
            $this->addError('newDomain', $why);

            return;
        }
        if ($why = $renames->nameRefusal($site, $name, $user)) {
            $this->addError('newDomain', $why);

            return;
        }
        $old = in_array($this->renameOld, SiteRename::OLD, true) ? $this->renameOld : SiteRename::OLD_REDIRECT;
        if ($why = $renames->oldRefusal($site, $old)) {
            $this->addError('renameOld', $why);

            return;
        }
        // 客户总会得到备份；只有磁盘已满时才跳过。
        $backup = $this->renameNoRoom === null && ($this->renameBackup || ! $user->is_admin);
        $renames->start($site, $name, $this->renameWww, $old, $backup, $user);
        $this->renaming = false;
    }

    public function undoRename(int $id): void
    {
        $rename = SiteRename::where('site_id', $this->siteId)->find($id);
        if ($rename === null) {
            return;
        }
        $result = app(SiteRenames::class)->undo($rename, auth()->user());
        if (is_string($result)) {
            $this->dispatch('toast', message: $result);
        }
    }

    /**
     * 站点最近一次重命名的日志，从 $offset 开始。
     *
     * @return array{data: string, offset: int, more: bool, done: bool, error?: string}|null
     */
    #[Json, Renderless]
    public function readRun(string $run, int $offset = 0): ?array
    {
        $rename = SiteRename::where('site_id', $this->siteId)->where('run', $run)->first();
        if ($rename === null || $this->site() === null) {
            return null;
        }
        try {
            $chunk = app(AgentClient::class)->call('backup.run.read', ['run' => $run, 'offset' => max(0, $offset)]);
        } catch (AgentException) {
            return ['data' => '', 'offset' => $offset, 'more' => false, 'done' => ! $rename->isRunning(), 'error' => __('The server agent cannot be reached.')];
        }
        $next = (int) ($chunk['offset'] ?? 0);

        return [
            'data' => (string) ($chunk['data'] ?? ''),
            'offset' => $next,
            'more' => $next < (int) ($chunk['size'] ?? 0),
            'done' => ! $rename->isRunning(),
        ];
    }

    public function render(): View
    {
        $site = $this->site();

        if ($site === null) {
            // 期间已被删除；refreshStatus() 会把浏览器送回列表。
            return view('livewire.sites.gone');
        }

        return view('livewire.sites.show', [
            'site' => $site,
            'otherSites' => $site->systemUser->sites()->whereKeyNot($site->id)->count(),
            // 优先使用站点自己的区域；附加域名可能拥有各自的区域。
            'zone' => $zone = DnsZone::withCount('records')->where('site_id', $site->id)->orderByRaw('name = ? desc', [$site->domain])->first(),
            // 保存站点记录的区域，也可能是父域名的区域（不会随站点一起删除）。
            'recordsZone' => $zone ?? app(Zones::class)->holding($site->domain)?->loadCount('records'),
            'subdomainCount' => $site->subdomains()->count(),
            'redirectCount' => $site->redirects()->count(),
            'databases' => Database::where('site_id', $site->id)->count(),
            'ftpAccounts' => FtpAccount::where('site_id', $site->id)->count(),
            'cronJobs' => CronJob::where('site_id', $site->id)->count(),
            'mail' => MailDomain::withCount('mailboxes', 'forwarders')->where('name', $site->domain)->first(),
            'webmail' => app(MailSettings::class)->webmailUrl(),
            'webmailApp' => MailSettings::WEBMAIL_APPS[app(MailSettings::class)->servedWebmailApp() ?? 'roundcube'],
            'wafInstalled' => app(Components::class)->isInstalled('modsecurity'),
            'openFindings' => SecurityFinding::open()->where('site_id', $site->id)->count(),
            'scanned' => SecurityScan::where(fn ($q) => $q->where('site_id', $site->id)->orWhere('scope', 'server'))->whereNotNull('finished_at')->exists(),
            'protectedDirs' => ProtectedDirectory::where('site_id', $site->id)->count(),
            'backingUp' => $site->status === SiteStatus::Deleting && BackupItem::where('site_id', $site->id)
                ->whereHas('backup', fn ($q) => $q->where('trigger', 'delete')->whereIn('status', ['queued', 'running']))->exists(),
            'deleteDays' => app(BackupSettings::class)->schedule()['delete_days'],
            'rename' => $rename = app(SiteRenames::class)->latest($site),
            'renamePlan' => $this->renaming && $this->newDomain !== '' && ! $this->getErrorBag()->has('newDomain')
                && app(SiteRenames::class)->nameRefusal($site, $this->newDomain, auth()->user()) === null
                ? app(SiteRenames::class)->plan($site, $this->newDomain, $this->renameWww, $this->renameOld) : null,
            'renameError' => $this->renaming && $this->newDomain !== '' ? app(SiteRenames::class)->nameRefusal($site, $this->newDomain, auth()->user()) : null,
            'renameUndo' => $rename?->undoUntil()?->isFuture() && $rename->site_id === $site->id && $site->domain === $rename->to_domain ? $rename->undoUntil() : null,
        ])->title($site->domain.' · Cpx');
    }

    /**
     * 从本页面删除此站点之前所创建的备份，
     * 前提是用户有权恢复它。
     */
    private function deleteBackup(): ?BackupItem
    {
        if ($this->backupSince === null) {
            return null;
        }

        return BackupItem::visibleTo(auth()->user())
            ->where('name', $this->domain)
            ->where('status', 'succeeded')
            ->where('created_at', '>=', Carbon::parse($this->backupSince)->subMinute())
            ->whereHas('backup', fn ($q) => $q->where('trigger', 'delete')->usable())
            ->latest('id')
            ->first();
    }

    private function site(): ?Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer', 'certificate', 'certificates')->find($this->siteId);
    }
}
