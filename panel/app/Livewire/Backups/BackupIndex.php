<?php

namespace App\Livewire\Backups;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Backup;
use App\Models\BackupItem;
use App\Models\BackupRestore;
use App\Models\BackupTarget;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\BackupImports;
use App\Services\Backups\Backups;
use App\Services\Backups\BackupSettings;
use App\Services\Backups\Restores;
use App\Services\Customers\Quotas;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Json;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * 备份：整个服务器和单个站点的备份、其目标位置
 * （兼容 S3 的存储、SFTP）以及计划。管理员可以看到所有内容；
 * 客户可以在其套餐范围内查看、创建、还原和下载自己站点的备份。
 */
#[Layout('components.layouts.app')]
#[Title('Backups · Cpx')]
#[ForCustomers(feature: 'backups', except: [
    'saveSchedule', 'restoreSchedule', 'togglePassphrase',
    'openTarget', 'saveTarget', 'testTarget', 'deleteTarget', 'restoreTarget',
    'openImport', 'newUpload', 'importUpload', 'importFile', 'scanTarget', 'adopt',
])]
class BackupIndex extends Component
{
    use WithPagination;

    public const TABS = ['backups' => 'Backups', 'destinations' => 'Destinations', 'schedule' => 'Schedule'];

    #[Url(except: 'backups')]
    public string $tab = 'backups';

    /** ''（全部）、server 或 site。 */
    #[Url(as: 'scope', except: '')]
    public string $scope = '';

    /** 仅显示某个站点的备份（来自该站点页面）。 */
    #[Url(as: 'site', except: 0)]
    public int $siteId = 0;

    /** 在某个站点内部打开（站点 → 站点 → 备份）：站点标题栏显示在上方。 */
    #[Locked]
    public bool $inSite = false;

    /** 上一次操作无法完成的原因。 */
    public ?string $refused = null;

    // “立即备份”
    public bool $backingUp = false;

    public string $backupScope = 'server';

    public ?int $backupSite = null;

    // “还原”
    public bool $restoring = false;

    public ?int $restoreBackupId = null;

    public ?int $restoreItemId = null;

    /** @var list<string> */
    public array $restoreParts = [];

    public bool $safety = true;

    // 备份的归档文件
    public ?int $detailId = null;

    // 备份或还原的进度：['backup'|'restore', id]
    public ?array $running = null;

    // 删除
    public ?int $deleteId = null;

    // 计划
    public bool $sEnabled = true;

    public string $sFrequency = 'daily';

    public string $sTime = '03:00';

    public int $sWeekday = 0;

    public bool $sIncremental = true;

    public int $sKeepDaily = 7;

    public int $sKeepWeekly = 4;

    public int $sKeepMonthly = 3;

    public int $sDeleteDays = 30;

    public string $sTarget = '';

    public bool $sKeepLocal = false;

    public bool $sEncrypt = true;

    public string $sExclude = '';

    /** @var list<string> */
    public array $sSkip = [];

    public bool $showPassphrase = false;

    // 目标表单
    public bool $editingTarget = false;

    public ?int $targetId = null;

    public string $tName = '';

    public string $tType = 's3';

    public string $tProvider = 'aws';

    public string $tEndpoint = '';

    public string $tRegion = '';

    public string $tBucket = '';

    public string $tAccessKey = '';

    public string $tSecretKey = '';

    public bool $tPathStyle = false;

    public string $tFolder = 'cpx';

    public string $tHost = '';

    public int $tPort = 22;

    public string $tUser = '';

    public string $tPassword = '';

    public bool $tPassive = true;

    public bool $tTLS = false;

    // 导入
    public bool $importing = false;

    public string $importFrom = 'upload';

    public string $importPassphrase = '';

    public ?int $scanTargetId = null;

    /** @var list<array<string, mixed>>|null */
    public ?array $scanResults = null;

    public function mount(BackupSettings $settings, ?int $site = null): void
    {
        if ($site !== null) {
            $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
            $this->inSite = true;
        }
        if (! array_key_exists($this->tab, self::TABS) || ! auth()->user()->is_admin || $this->inSite) {
            $this->tab = 'backups';
        }
        // ?tab=（旧链接或手写的 URL）中的翻译标签
        // 不能传到页面：它不是标签页。
        $this->tab = $this->validTab($this->tab);
        if ($this->siteId !== 0 && Site::visibleTo(auth()->user())->whereKey($this->siteId)->doesntExist()) {
            $this->siteId = 0;
        }
        $this->fillSchedule($settings);
        // 在有任务运行期间回到页面：显示其进度。
        $restore = BackupRestore::whereIn('status', ['queued', 'running'])->when(! auth()->user()->is_admin, fn ($q) => $q->where('user_id', auth()->id()))->latest('id')->first();
        if ($restore !== null) {
            $this->running = ['restore', $restore->id];
        }
    }

    /**
     * 查询字符串的值可能是翻译后的标签；只有 TABS 中的键
     * 才是标签页。
     */
    private function validTab(string $tab): string
    {
        return array_key_exists($tab, self::TABS) ? $tab : 'backups';
    }

    public function updatedScope(): void
    {
        $this->resetPage();
    }

    // ---- 创建备份 -------------------------------------------------

    public function openBackup(): void
    {
        $this->refused = null;
        $this->resetValidation();
        $sites = $this->sites();
        $this->backupScope = auth()->user()->is_admin && $this->siteId === 0 ? 'server' : 'site';
        $this->backupSite = $this->siteId !== 0 ? $this->siteId : $sites->first()?->id;
        $this->backingUp = true;
    }

    public function startBackup(Backups $backups): void
    {
        $user = auth()->user();
        if ($this->backupScope === 'server' && $user->is_admin) {
            $result = $backups->startServer($user);
        } else {
            $site = Site::visibleTo($user)->with('systemUser.customer.package')->find($this->backupSite);
            if ($site === null) {
                $this->addError('backupSite', __('Choose a site.'));

                return;
            }
            $result = $backups->startSite($site, $user);
        }
        if (is_string($result)) {
            $this->addError('backupSite', $result);

            return;
        }
        $this->backingUp = false;
        $this->running = ['backup', $result->id];
        $this->dispatch('toast', message: $result->scope === 'server' ? __('Backing up the whole server.') : __('Backing up :value.', ['value' => $result->items()->value('name')]));
    }

    // ---- 还原 -------------------------------------------------------

    public function openRestore(int $backupId, ?int $itemId = null): void
    {
        $this->refused = null;
        $backup = $this->visibleBackups()->usable()->find($backupId);
        if ($backup === null) {
            return;
        }
        $items = $this->restorableItems($backup);
        $item = $itemId !== null ? $items->firstWhere('id', $itemId) : ($this->siteId !== 0 ? $items->firstWhere('site_id', $this->siteId) : null) ?? $items->first();
        if ($item === null) {
            $this->refused = __('This backup has no site that can be restored.');

            return;
        }
        $this->restoreBackupId = $backup->id;
        $this->restoreItemId = $item->id;
        // 已不存在的站点会完整恢复。
        $this->restoreParts = app(Restores::class)->siteFor($item) === null ? $item->restorable()
            : (array_values(array_intersect(['files', 'databases'], $item->restorable())) ?: $item->restorable());
        $this->safety = true;
        $this->resetValidation();
        $this->restoring = true;
    }

    public function updatedRestoreItemId(): void
    {
        $item = $this->restoreItem();
        $this->restoreParts = $item ? array_values(array_intersect($this->restoreParts, $item->restorable())) : [];
    }

    public function restore(Restores $restores): void
    {
        $item = $this->restoreItem();
        if ($item === null) {
            $this->restoring = false;

            return;
        }
        $this->validate(['restoreParts' => ['required', 'array', 'min:1'], 'restoreParts.*' => [Rule::in($item->restorable())]],
            ['restoreParts.required' => __('Choose at least one thing.'), 'restoreParts.min' => __('Choose at least one thing.')]);
        $result = $restores->start($item, $this->restoreParts, $this->safety, auth()->user());
        if (is_string($result)) {
            $this->addError('restoreParts', $result);

            return;
        }
        $this->restoring = false;
        $this->running = ['restore', $result->id];
        $this->dispatch('toast', message: __('Restoring :name.', ['name' => $item->name]));
    }

    /**
     * 恢复到某次还原之前的状态。
     */
    public function undoRestore(int $restoreId, Restores $restores): void
    {
        $restore = $this->visibleRestores()->find($restoreId);
        if ($restore === null) {
            return;
        }
        $result = $restores->undo($restore, auth()->user());
        if (is_string($result)) {
            $this->refused = $result;

            return;
        }
        $this->running = ['restore', $result->id];
        $this->dispatch('toast', message: __('Returning to the state before the restore.'));
    }

    // ---- 进度 --------------------------------------------------------

    public function showRun(string $kind, int $id): void
    {
        $exists = $kind === 'restore' ? $this->visibleRestores()->whereKey($id)->exists() : $this->visibleBackups()->whereKey($id)->exists();
        if ($exists) {
            $this->running = [$kind, $id];
        }
    }

    public function closeRun(): void
    {
        $this->running = null;
    }

    /**
     * 所显示的备份或还原日志，从 $offset 开始。
     *
     * @return array{data: string, offset: int, more: bool, done: bool, status: string, error?: ?string}|null
     */
    #[Json, Renderless]
    public function readRun(string $run, int $offset = 0): ?array
    {
        $op = $this->visibleBackups()->where('run', $run)->first() ?? $this->visibleRestores()->where('run', $run)->first();
        if ($op === null) {
            return null;
        }
        try {
            $chunk = app(AgentClient::class)->call('backup.run.read', ['run' => $run, 'offset' => max(0, $offset)]);
        } catch (AgentException) {
            return ['data' => '', 'offset' => $offset, 'more' => false, 'done' => ! $op->isRunning(), 'status' => $op->status, 'error' => __('The server agent cannot be reached.')];
        }
        $next = (int) ($chunk['offset'] ?? 0);

        return [
            'data' => (string) ($chunk['data'] ?? ''),
            'offset' => $next,
            'more' => $next < (int) ($chunk['size'] ?? 0),
            'done' => ! $op->isRunning(),
            'status' => $op->status,
            'error' => $op->status === 'failed' ? $op->error : null,
        ];
    }

    // ---- 备份的归档文件、下载、删除 ----------------------------

    public function openDetail(int $backupId): void
    {
        if ($this->visibleBackups()->whereKey($backupId)->exists()) {
            $this->detailId = $backupId;
        }
    }

    public function closeDetail(): void
    {
        $this->detailId = null;
    }

    /**
     * 将仅存在于目标位置的备份取回到此服务器，
     * 以便下载。
     */
    public function fetch(int $backupId, Backups $backups): void
    {
        $backup = $this->visibleBackups()->usable()->find($backupId);
        if ($backup === null) {
            return;
        }
        if (($why = $backups->fetch($backup)) !== null) {
            $this->refused = $why;

            return;
        }
        $this->dispatch('toast', message: __('The backup was fetched to this server; it can be downloaded for :cache_hours hours.', ['cache_hours' => Backups::CACHE_HOURS]));
    }

    public function askDelete(int $backupId): void
    {
        $backup = $this->deletable()->find($backupId);
        if ($backup !== null) {
            $this->detailId = null;
            $this->deleteId = $backup->id;
        }
    }

    public function delete(Backups $backups): void
    {
        $backup = $this->deleteId ? $this->deletable()->find($this->deleteId) : null;
        $this->deleteId = null;
        if ($backup === null) {
            return;
        }
        $ids = $backups->delete($backup);
        $this->dispatch('toast', message: count($ids) > 1 ? __(':ids backup deleted.|:ids backups deleted.', ['ids' => count($ids)]) : __('Backup deleted.'), source: $this->getId(), undo: ['method' => 'undoDelete', 'args' => [$ids]]);
    }

    /**
     * @param  list<int>  $ids
     */
    public function undoDelete(array $ids, Backups $backups): void
    {
        $mine = Backup::whereIn('id', array_map('intval', $ids))->where('status', 'deleted')
            ->when(! auth()->user()->is_admin, fn ($q) => $q->where('customer_id', auth()->user()->customer_id))->pluck('id')->all();
        $backups->undoDelete($mine);
    }

    // ---- 计划（管理员） -----------------------------------------

    public function saveSchedule(BackupSettings $settings): void
    {
        $this->validate([
            'sFrequency' => ['required', Rule::in(array_keys(BackupSettings::FREQUENCIES))],
            'sTime' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'sWeekday' => ['required', 'integer', 'between:0,6'],
            'sKeepDaily' => ['required', 'integer', 'between:0,90'],
            'sKeepWeekly' => ['required', 'integer', 'between:0,52'],
            'sKeepMonthly' => ['required', 'integer', 'between:0,60'],
            'sDeleteDays' => ['required', 'integer', 'between:1,365'],
            'sTarget' => ['nullable', Rule::in(BackupTarget::pluck('id')->map(fn ($id) => (string) $id)->all())],
            'sSkip.*' => ['string'],
        ], ['sTime.regex' => __('Write the time as HH:MM, for example 03:00.')], ['sKeepDaily' => __('daily'), 'sKeepWeekly' => __('weekly'), 'sKeepMonthly' => __('monthly'), 'sDeleteDays' => __('days')]);
        $exclude = collect(preg_split('/[\r\n,]+/', $this->sExclude))->map(fn ($p) => trim($p))->filter()->values();
        foreach ($exclude as $pattern) {
            if (! preg_match('/^[^\x00-\x1f\'"\\\\]{1,200}$/', $pattern) || str_starts_with($pattern, '-')) {
                $this->addError('sExclude', __('":pattern" cannot be used.', ['pattern' => $pattern]));

                return;
            }
        }
        $before = $settings->schedule();
        $settings->save([
            'enabled' => $this->sEnabled,
            'frequency' => $this->sFrequency,
            'time' => $this->sTime,
            'weekday' => $this->sWeekday,
            'incremental' => $this->sIncremental,
            'keep_daily' => $this->sKeepDaily,
            'keep_weekly' => $this->sKeepWeekly,
            'keep_monthly' => $this->sKeepMonthly,
            'delete_days' => $this->sDeleteDays,
            'target_id' => $this->sTarget === '' ? null : (int) $this->sTarget,
            'keep_local' => $this->sKeepLocal,
            'encrypt' => $this->sEncrypt,
            'exclude' => $exclude->all(),
            'skip_sites' => array_values(array_intersect($this->sSkip, Site::pluck('domain')->all())),
        ]);
        $this->dispatch('toast', message: __('Backup schedule saved.'), source: $this->getId(), undo: ['method' => 'restoreSchedule', 'args' => [$before]]);
    }

    /**
     * @param  array<string, mixed>  $before
     */
    public function restoreSchedule(array $before, BackupSettings $settings): void
    {
        $settings->save($before);
        $this->fillSchedule($settings);
    }

    public function togglePassphrase(): void
    {
        $this->showPassphrase = ! $this->showPassphrase;
    }

    // ---- 目标（管理员） -----------------------------------------

    public function openTarget(?int $id = null): void
    {
        $this->resetValidation();
        $this->refused = null;
        $t = $id ? BackupTarget::find($id) : null;
        $c = $t?->config ?? [];
        $this->targetId = $t?->id;
        $this->tName = $t?->name ?? '';
        $this->tType = $t?->type ?? 's3';
        $this->tProvider = $c['provider'] ?? (array_key_exists($this->tType, BackupTarget::PROVIDERS) ? $this->tType : 'aws');
        [, $endpoint, $region, $path] = BackupTarget::PROVIDERS[$this->tProvider];
        $this->tEndpoint = $c['endpoint'] ?? str_replace('{region}', $c['region'] ?? $region, $endpoint);
        $this->tRegion = $c['region'] ?? $region;
        $this->tBucket = $c['bucket'] ?? '';
        $this->tAccessKey = $c['access_key'] ?? '';
        // 已保存的密钥不会回传到浏览器。
        $this->tSecretKey = '';
        $this->tPassword = '';
        $this->tPathStyle = (bool) ($c['path_style'] ?? $path);
        $this->tFolder = $t ? ($c['folder'] ?? '') : 'cpx';
        $this->tHost = $c['host'] ?? '';
        $this->tPort = (int) ($c['port'] ?? ($this->tType === 'ftp' ? 21 : 22));
        $this->tUser = $c['user'] ?? '';
        $this->tPassive = (bool) ($c['passive'] ?? true);
        $this->tTLS = (bool) ($c['tls'] ?? false);
        $this->editingTarget = true;
    }

    public function updatedTType(): void
    {
        $this->tPort = $this->tType === 'ftp' ? 21 : 22;
        if ($this->tType === 's3') {
            $this->tProvider = 'aws';
        }
        if (array_key_exists($this->tType, BackupTarget::PROVIDERS)) {
            $this->tProvider = $this->tType;
            $this->updatedTProvider();
        }
    }

    public function updatedTProvider(): void
    {
        [, $endpoint, $region, $path] = BackupTarget::PROVIDERS[$this->tProvider] ?? BackupTarget::PROVIDERS['minio'];
        $this->tRegion = $region;
        $this->tEndpoint = str_replace('{region}', $region, $endpoint);
        $this->tPathStyle = $path;
    }

    public function updatedTRegion(): void
    {
        $endpoint = BackupTarget::PROVIDERS[$this->tProvider][1] ?? '';
        if (str_contains($endpoint, '{region}')) {
            $this->tEndpoint = str_replace('{region}', $this->tRegion, $endpoint);
        }
    }

    /**
     * 使用表单中的值测试目标，仅在测试通过后才保存。
     */
    public function saveTarget(Backups $backups): void
    {
        $existing = $this->targetId ? BackupTarget::find($this->targetId) : null;
        $this->tName = trim($this->tName);
        $this->tFolder = trim($this->tFolder, ' /');
        $rules = [
            'tName' => ['required', 'string', 'max:64'],
            'tType' => ['required', Rule::in(array_keys(BackupTarget::TYPES))],
            'tFolder' => ['nullable', 'max:120', 'regex:/^[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*$/'],
        ];
        if (BackupTarget::isObjectType($this->tType)) {
            $rules += [
                'tBucket' => ['required', 'regex:/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/'],
                'tRegion' => ['nullable', 'regex:/^[a-z0-9-]{1,32}$/'],
                'tEndpoint' => [$this->tType === 'r2' || ($this->tType === 's3' && $this->tProvider === 'r2') ? 'required' : 'nullable', 'max:255'],
                'tAccessKey' => ['required', 'max:256'],
                'tSecretKey' => [$existing ? 'nullable' : 'required', 'max:256'],
            ];
        } else {
            $rules += [
                'tHost' => ['required', 'max:253'],
                'tPort' => ['required', 'integer', 'between:1,65535'],
                'tUser' => $this->tType === 'ftp'
                    ? ['required', 'string', 'max:255', 'regex:/^[^\r\n]+$/']
                    : ['required', 'regex:/^[A-Za-z0-9._][A-Za-z0-9._-]{0,63}$/'],
            ];
            if ($this->tType === 'ftp') {
                $rules += [
                    'tPassword' => [$existing ? 'nullable' : 'required', 'string', 'max:1024', 'regex:/^[^\r\n]+$/'],
                    'tPassive' => ['boolean'],
                    'tTLS' => ['boolean'],
                ];
            }
        }
        $this->validate($rules, [
            'tFolder.regex' => __('The folder may contain only letters, digits, . _ - and /.'),
            'tBucket.regex' => __('Enter a valid bucket name (lowercase letters, digits, - and .).'),
        ], ['tName' => 'name', 'tBucket' => 'bucket', 'tAccessKey' => __('access key'), 'tSecretKey' => __('secret key'), 'tHost' => 'server', 'tUser' => __('user'), 'tPassword' => __('password'), 'tRegion' => __('region'), 'tFolder' => __('folder')]);

        $old = $existing?->config ?? [];
        if (BackupTarget::isObjectType($this->tType)) {
            $config = [
                'provider' => $this->tProvider,
                'endpoint' => trim($this->tEndpoint),
                'region' => trim($this->tRegion),
                'bucket' => $this->tBucket,
                'access_key' => trim($this->tAccessKey),
                'secret_key' => $this->tSecretKey !== '' ? trim($this->tSecretKey) : ($old['secret_key'] ?? ''),
                'path_style' => $this->tPathStyle,
                'folder' => $this->tFolder,
            ];
        } elseif ($this->tType === 'ftp') {
            $config = [
                'host' => trim($this->tHost),
                'port' => $this->tPort,
                'user' => $this->tUser,
                'password' => $this->tPassword !== '' ? $this->tPassword : ($old['password'] ?? ''),
                'passive' => $this->tPassive,
                'tls' => $this->tTLS,
                'folder' => $this->tFolder,
            ];
        } else {
            $config = [
                'host' => trim($this->tHost),
                'port' => $this->tPort,
                'user' => $this->tUser,
                'folder' => $this->tFolder,
                // 只要服务器不变，之前学到的主机密钥就保留。
                'host_key' => ($old['host'] ?? null) === trim($this->tHost) && ($old['port'] ?? 22) == $this->tPort ? ($old['host_key'] ?? '') : '',
                'fingerprint' => ($old['host'] ?? null) === trim($this->tHost) ? ($old['fingerprint'] ?? null) : null,
            ];
        }
        $probe = $existing ?? new BackupTarget;
        $previous = $existing?->only(['name', 'type', 'config', 'status', 'last_error', 'tested_at']);
        $probe->fill(['name' => $this->tName, 'type' => $this->tType, 'config' => $config]);
        // 先测试再保存；测试失败的目标不会保留。
        $probe->save();
        if (($why = $backups->test($probe)) !== null) {
            if ($previous === null) {
                $probe->forceDelete();
            } else {
                $probe->fill($previous)->save();
            }
            $this->addError('tName', __('The connection test failed, not saved: :why', ['why' => $why]));

            return;
        }
        $this->editingTarget = false;
        $this->dispatch('toast', message: __(':name: connection and write test passed, saved.', ['name' => $probe->name]));
    }

    public function testTarget(int $id, Backups $backups): void
    {
        $target = BackupTarget::find($id);
        if ($target === null) {
            return;
        }
        $why = $backups->test($target);
        $this->dispatch('toast', message: $why === null ? __(':name: connection and write test passed.', ['name' => $target->name]) : "{$target->name}: {$why}");
    }

    public function deleteTarget(int $id, BackupSettings $settings): void
    {
        $target = BackupTarget::find($id);
        if ($target === null) {
            return;
        }
        if ((int) $settings->schedule()['target_id'] === $target->id) {
            $this->refused = __(':name is the destination of scheduled backups; choose another destination under Schedule first.', ['name' => $target->name]);

            return;
        }
        $target->delete();
        $this->dispatch('toast', message: __(':name removed. The backups on it were not deleted.', ['name' => $target->name]), source: $this->getId(), undo: ['method' => 'restoreTarget', 'args' => [$target->id]]);
    }

    public function restoreTarget(int $id): void
    {
        BackupTarget::onlyTrashed()->find($id)?->restore();
    }

    // ---- 导入（管理员） ---------------------------------------

    public function openImport(): void
    {
        $this->resetValidation();
        $this->importFrom = 'upload';
        $this->importPassphrase = '';
        $this->scanResults = null;
        $this->scanTargetId = BackupTarget::orderBy('name')->value('id');
        $this->importing = true;
    }

    /**
     * 供浏览器上传归档文件时使用的新上传 id。
     */
    #[Renderless]
    public function newUpload(): string
    {
        return 'up-'.Str::lower(Str::random(20));
    }

    public function importUpload(string $upload, BackupImports $imports): void
    {
        if (! preg_match('/^up-[a-z0-9]{20}$/', $upload)) {
            return;
        }
        $this->finishImport($imports->import(null, $upload, $this->importPassphrase ?: null, auth()->user()));
    }

    public function importFile(string $file, BackupImports $imports): void
    {
        $this->finishImport($imports->import($file, null, $this->importPassphrase ?: null, auth()->user()));
    }

    public function scanTarget(BackupImports $imports): void
    {
        $target = BackupTarget::find($this->scanTargetId);
        if ($target === null) {
            $this->addError('scanTargetId', __('Choose a destination.'));

            return;
        }
        $found = $imports->scan($target);
        if (is_string($found)) {
            $this->addError('scanTargetId', $found);

            return;
        }
        $this->scanResults = $found;
    }

    public function adopt(string $key, BackupImports $imports): void
    {
        $target = BackupTarget::find($this->scanTargetId);
        if ($target === null || $this->scanResults === null) {
            return;
        }
        $this->finishImport($imports->adopt($target, $this->scanResults, $key, $this->importPassphrase ?: null, auth()->user()));
    }

    private function finishImport(Backup|string $result): void
    {
        $this->resetErrorBag('importPassphrase');
        if (is_string($result)) {
            $this->addError('importPassphrase', $result);

            return;
        }
        $this->importing = false;
        $this->scope = '';
        $this->dispatch('toast', message: __('The backup was added to the list; use "Restore" to restore it.'));
    }

    // ---- 页面 ---------------------------------------------------------------

    public function render(Backups $backups, BackupSettings $settings, BackupImports $imports, Quotas $quotas): View
    {
        $user = auth()->user();
        if (! $user->is_admin || $this->inSite) {
            $this->tab = 'backups';
        }
        $this->tab = $this->validTab($this->tab);
        $itemRows = ! $user->is_admin || $this->siteId !== 0;
        $data = [
            'itemRows' => $itemRows,
            'filterSite' => $this->siteId !== 0 ? Site::visibleTo($user)->find($this->siteId) : null,
            'next' => $settings->next(now()),
            'summary' => $settings->summary(),
            'busy' => $backups->busy(),
            'sites' => $this->sites(),
            'publicKey' => null,
            'editing' => null,
            'importTargets' => collect(),
        ];
        if ($this->tab === 'backups') {
            if ($itemRows) {
                $data['rows'] = BackupItem::visibleTo($user)
                    ->with('backup.target', 'site')
                    ->where('name', '!=', 'panel')
                    ->whereHas('backup', fn ($q) => $q->where('status', '!=', 'deleted')->when($this->scope !== '', fn ($q) => $q->where('scope', $this->scope)))
                    ->when($this->siteId !== 0, fn ($q) => $q->where(fn ($q) => $q->where('site_id', $this->siteId)->orWhere('name', Site::visibleTo($user)->find($this->siteId)?->domain)))
                    ->orderByDesc('backup_id')
                    ->paginate(25);
                $data['total'] = (int) BackupItem::visibleTo($user)->where('status', 'succeeded')->whereHas('backup', fn ($q) => $q->usable())
                    ->when($this->siteId !== 0, fn ($q) => $q->where('site_id', $this->siteId))->sum('size');
            } else {
                $data['rows'] = Backup::with('target', 'items')
                    ->where('status', '!=', 'deleted')
                    ->when($this->scope !== '', fn ($q) => $q->where('scope', $this->scope))
                    ->orderByDesc('id')
                    ->paginate(25);
                $data['total'] = (int) Backup::usable()->sum('size');
            }
            $data['lastBackup'] = $user->is_admin
                ? Backup::usable()->where('scope', 'server')->latest('finished_at')->first()
                : Backup::usable()->whereHas('items', fn ($q) => $q->visibleTo($user)->where('status', 'succeeded'))->latest('finished_at')->first();
            $data['problems'] = $user->is_admin ? $backups->problems() : [];
            if ($user->isCustomer()) {
                $data['quota'] = $quotas->report($user->customer)['backups'];
            }
        }
        if ($user->is_admin && $this->tab === 'destinations') {
            $data['targets'] = BackupTarget::orderBy('name')->get();
            $data['usage'] = Backup::usable()->where('remote', true)->groupBy('target_id')->selectRaw('target_id, sum(size) as total')->pluck('total', 'target_id');
            $data['status'] = $backups->status();
        }
        if ($user->is_admin && $this->tab === 'schedule') {
            $data['targets'] = BackupTarget::orderBy('name')->get();
            $data['passphrase'] = $this->showPassphrase ? $settings->passphrase() : null;
            $data['allSites'] = Site::whereDoesntHave('preview')->orderBy('domain')->pluck('domain');
        }
        if ($this->editingTarget) {
            $data['publicKey'] = $this->tType === 'sftp' ? ($backups->status()['public_key'] ?? null) : null;
            $data['editing'] = $this->targetId ? BackupTarget::find($this->targetId) : null;
        }
        if ($this->importing && $user->is_admin) {
            $data['importTargets'] = BackupTarget::orderBy('name')->get();
            if ($this->importFrom === 'folder') {
                try {
                    $data['importFiles'] = $imports->files();
                } catch (AgentException $e) {
                    $data['importFiles'] = [];
                    $data['importError'] = $e->reason ?: __('The server agent cannot be reached.');
                }
            }
        }
        if ($this->restoring && ($item = $this->restoreItem()) !== null) {
            $backup = $item->backup;
            $data['restoreBackup'] = $backup;
            $data['restoreItems'] = $this->restorableItems($backup);
            $data['restoreItem'] = $item;
            $data['restoreSite'] = app(Restores::class)->siteFor($item);
        }
        if ($this->detailId !== null) {
            $data['detail'] = $this->visibleBackups()->with('target', 'base')->find($this->detailId);
            $data['detailItems'] = $data['detail'] ? BackupItem::visibleTo($user)->where('backup_id', $this->detailId)->orderByRaw("name = 'panel' desc")->orderBy('name')->get() : collect();
            $data['detailDependents'] = $data['detail'] && $user->is_admin ? $backups->dependents($data['detail'])->count() : 0;
        }
        if ($this->deleteId !== null) {
            $data['deleting'] = $this->deletable()->find($this->deleteId);
            $data['deletingDependents'] = $data['deleting'] ? $backups->dependents($data['deleting'])->count() : 0;
        }
        if ($this->running !== null) {
            [$kind, $id] = $this->running;
            $data['run'] = $kind === 'restore' ? $this->visibleRestores()->with('item.backup', 'safetyBackup')->find($id) : $this->visibleBackups()->with('items')->find($id);
            $data['runKind'] = $kind;
        }

        return view('livewire.backups.index', $data);
    }

    private function fillSchedule(BackupSettings $settings): void
    {
        $s = $settings->schedule();
        $this->sEnabled = (bool) $s['enabled'];
        $this->sFrequency = (string) $s['frequency'];
        $this->sTime = (string) $s['time'];
        $this->sWeekday = (int) $s['weekday'];
        $this->sIncremental = (bool) $s['incremental'];
        $this->sKeepDaily = (int) $s['keep_daily'];
        $this->sKeepWeekly = (int) $s['keep_weekly'];
        $this->sKeepMonthly = (int) $s['keep_monthly'];
        $this->sDeleteDays = (int) $s['delete_days'];
        $this->sTarget = $s['target_id'] === null ? '' : (string) $s['target_id'];
        $this->sKeepLocal = (bool) $s['keep_local'];
        $this->sEncrypt = (bool) $s['encrypt'];
        $this->sExclude = implode("\n", $s['exclude']);
        $this->sSkip = array_values($s['skip_sites']);
    }

    /**
     * 该账户可以备份的站点。
     *
     * @return Collection<int, Site>
     */
    private function sites(): Collection
    {
        return Site::visibleTo(auth()->user())->whereDoesntHave('preview')->whereNotNull('provisioned_at')->orderBy('domain')->get(['id', 'domain']);
    }

    /**
     * 用户可以看到的备份：管理员为全部；客户为包含其某个站点的备份。
     *
     * @return Builder<Backup>
     */
    private function visibleBackups(): Builder
    {
        $user = auth()->user();

        return Backup::query()->when(! $user->is_admin, fn ($q) => $q->whereHas('items', fn ($i) => $i->visibleTo($user)));
    }

    /**
     * @return Builder<BackupRestore>
     */
    private function visibleRestores(): Builder
    {
        $user = auth()->user();

        return BackupRestore::query()->when(! $user->is_admin, fn ($q) => $q->whereIn('site_id', Site::visibleTo($user)->select('sites.id')));
    }

    /**
     * 用户可以删除的备份：管理员可删除任意备份，客户只能删除
     * 自己的手动备份。
     *
     * @return Builder<Backup>
     */
    private function deletable(): Builder
    {
        $user = auth()->user();

        return Backup::whereIn('status', ['succeeded', 'partial', 'failed'])
            ->when(! $user->is_admin, fn ($q) => $q->where('customer_id', $user->customer_id)->where('trigger', 'manual'));
    }

    /**
     * 用户可以还原的备份归档文件。
     *
     * @return Collection<int, BackupItem>
     */
    private function restorableItems(Backup $backup): Collection
    {
        return BackupItem::visibleTo(auth()->user())->with('backup')->where('backup_id', $backup->id)
            ->where('name', '!=', 'panel')->where('status', 'succeeded')->orderBy('name')->get();
    }

    private function restoreItem(): ?BackupItem
    {
        return $this->restoreItemId === null ? null : BackupItem::visibleTo(auth()->user())->with('backup')
            ->where('backup_id', $this->restoreBackupId)->where('name', '!=', 'panel')->find($this->restoreItemId);
    }
}
