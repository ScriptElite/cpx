<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\FtpAccount;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use App\Services\Files\FileManager;
use App\Services\Security\Scans;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 文件管理器：站点的文件夹（/home/<account>/web/<domain>），每次查看
 * 一个文件夹。上传、下载和编辑器的文本经由 SiteFileController 处理，
 * 其余都在这里。删除或覆盖的内容都会进入站点的回收站，因此每次更改
 * 都可以撤销。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteFiles extends Component
{
    public int $siteId;

    /** 显示的文件夹，相对于站点的文件夹。 */
    #[Url(as: 'path', except: '')]
    public string $path = '';

    /** 按名称筛选此文件夹；按回车也会在其下级目录中搜索。 */
    public string $search = '';

    /** @var list<array<string, mixed>>|null 在文件夹下方搜索的结果 */
    public ?array $results = null;

    public bool $resultsTruncated = false;

    /** @var list<string> */
    public array $selected = [];

    /**
     * 打开的删除或权限对话框所作用的对象：所选项目，
     * 或某一行的条目（不改变所选项目）。
     *
     * @var list<string>
     */
    public array $targets = [];

    // 新建文件 / 文件夹
    public string $newKind = '';

    public string $newName = '';

    // 重命名
    public ?string $renamePath = null;

    public string $renameName = '';

    // 权限
    public bool $permOpen = false;

    public string $permMode = '644';

    public bool $recursive = false;

    public string $dirMode = '755';

    public string $fileMode = '644';

    // 移动 / 复制
    public string $transfer = '';

    public string $transferTo = '';

    /** @var list<string> 目标文件夹中已存在的同名项，等待选择覆盖或跳过 */
    public array $conflicts = [];

    // 压缩
    public bool $compressOpen = false;

    public string $archiveName = '';

    public string $archiveFormat = 'zip';

    // 解压
    public ?string $extractPath = null;

    public string $extractTo = '';

    public bool $extractOverwrite = false;

    public bool $deleteOpen = false;

    public bool $trashOpen = false;

    public bool $emptyTrashOpen = false;

    /** @var list<string>|null 安全扫描标记出的已上传文件 */
    public ?array $flagged = null;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
        $this->path = $this->cleanPath($this->path);
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer.package')->findOrFail($this->siteId);
    }

    private function cleanPath(string $path): string
    {
        $parts = array_filter(explode('/', $path), fn ($p) => $p !== '' && $p !== '.' && $p !== '..');

        return implode('/', $parts);
    }

    private function join(string $name): string
    {
        return ltrim($this->path.'/'.$name, '/');
    }

    /**
     * 执行一次操作；若被拒绝则显示提示并返回 null。
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function run(string $op, array $params = [], ?float $timeout = null): ?array
    {
        try {
            return app(FileManager::class)->call($this->site(), $op, $params, $timeout);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: FileManager::message($e));

            return null;
        }
    }

    private function undoToast(string $message, string $method, array $args): void
    {
        $this->dispatch('toast', message: $message, source: $this->getId(), undo: ['method' => $method, 'args' => $args]);
    }

    public function open(string $path): void
    {
        $this->path = $this->cleanPath($path);
        $this->reset('selected', 'search', 'results');
    }

    public function updatedSearch(): void
    {
        $this->results = null;
    }

    public function searchAll(): void
    {
        $q = trim($this->search);
        if ($q === '') {
            $this->results = null;

            return;
        }
        $res = $this->run('search', ['path' => $this->path, 'query' => $q], 30);
        if ($res !== null) {
            $this->results = $res['entries'] ?? [];
            $this->resultsTruncated = (bool) ($res['truncated'] ?? false);
        }
    }

    // --- 新建文件或文件夹 ---

    public function openNew(string $kind): void
    {
        $this->resetValidation();
        $this->newKind = $kind === 'folder' ? 'folder' : 'file';
        $this->newName = '';
    }

    public function create(): void
    {
        $name = trim($this->newName);
        if ($name === '' || str_contains($name, '/')) {
            $this->addError('newName', __('Write a name; "/" cannot be used.'));

            return;
        }
        $folder = $this->newKind === 'folder';
        $res = $this->run($folder ? 'mkdir' : 'create', ['path' => $this->path, 'name' => $name]);
        if ($res === null) {
            return;
        }
        $this->newKind = '';
        $this->undoToast(($folder ? __('Folder created: :name', ['name' => $name]) : __('File created: :name', ['name' => $name])), 'remove', [[$res['path']]]);
    }

    /**
     * 新建、复制、压缩或新上传的撤销：新条目会被移入回收站。
     *
     * @param  list<string>  $paths
     */
    public function remove(array $paths): void
    {
        if ($this->run('delete', ['paths' => array_values($paths)]) !== null) {
            $this->dispatch('toast', message: __('Undone.'));
        }
    }

    // --- 重命名 ---

    public function openRename(string $path): void
    {
        $this->resetValidation();
        $this->renamePath = $path;
        $this->renameName = basename($path);
    }

    public function rename(): void
    {
        $name = trim($this->renameName);
        if ($name === '' || str_contains($name, '/')) {
            $this->addError('renameName', __('Write a name; "/" cannot be used.'));

            return;
        }
        $from = (string) $this->renamePath;
        $res = $this->run('rename', ['path' => $from, 'name' => $name]);
        if ($res === null) {
            return;
        }
        $this->renamePath = null;
        $this->selected = [];
        if (($res['path'] ?? $from) !== $from) {
            $this->undoToast(__('Renamed: :name', ['name' => $name]), 'undoRename', [$res['path'], basename($from)]);
        }
    }

    public function undoRename(string $path, string $name): void
    {
        if ($this->run('rename', ['path' => $path, 'name' => $name]) !== null) {
            $this->dispatch('toast', message: __('Undone.'));
        }
    }

    // --- 删除与回收站 ---

    public function confirmDelete(?string $path = null): void
    {
        $this->targets = $path !== null ? [$path] : array_values($this->selected);
        $this->deleteOpen = $this->targets !== [];
    }

    public function delete(): void
    {
        $this->deleteOpen = false;
        $res = $this->run('delete', ['paths' => $this->targets]);
        if ($res === null) {
            return;
        }
        $ids = $res['ids'] ?? [];
        $count = count($ids);
        $this->unselectTargets();
        $this->undoToast(trans_choice(':count item moved to the trash.|:count items moved to the trash.', $count), 'restoreTrash', [$ids]);
    }

    /**
     * @param  list<string>  $ids
     */
    public function restoreTrash(array $ids): void
    {
        $res = $this->run('trash.restore', ['ids' => array_values($ids)]);
        if ($res !== null) {
            $restored = $res['restored'] ?? [];
            $this->dispatch('toast', message: count($restored) === 1 ? __('Restored: :path', ['path' => $restored[0]['path']]) : __(':restored item restored.|:restored items restored.', ['restored' => count($restored)]));
        }
    }

    public function emptyTrash(): void
    {
        $this->emptyTrashOpen = false;
        $res = $this->run('trash.delete', ['ids' => []]);
        if ($res !== null) {
            $this->dispatch('toast', message: __('Trash emptied.'));
        }
    }

    public function deleteFromTrash(string $id): void
    {
        $this->run('trash.delete', ['ids' => [$id]]);
    }

    // --- 移动与复制 ---

    public function openTransfer(string $kind): void
    {
        if ($this->selected === []) {
            return;
        }
        $this->resetValidation();
        $this->conflicts = [];
        $this->transfer = $kind === 'copy' ? 'copy' : 'move';
        $this->transferTo = $this->path;
    }

    public function transferSelected(): void
    {
        $to = $this->cleanPath($this->transferTo);
        $paths = array_values($this->selected);
        // 目标中已有同名条目时，先让用户选择覆盖还是跳过，再执行。
        $this->conflicts = $this->transferConflicts($paths, $to);
        if ($this->conflicts !== []) {
            return;
        }
        $this->finishTransfer($paths, $to);
    }

    /**
     * 用户已对同名冲突作出选择：覆盖（旧文件进入回收站）或跳过。
     */
    public function confirmTransfer(string $strategy): void
    {
        $to = $this->cleanPath($this->transferTo);
        $paths = array_values($this->selected);
        $conflicts = $this->conflicts;
        $this->conflicts = [];
        $skipped = 0;
        if ($strategy === 'skip') {
            $paths = array_values(array_diff($paths, $conflicts));
            $skipped = count($conflicts);
        } else {
            // 覆盖：目标里的同名条目先移入回收站，复制/移动就能进行。
            $targets = array_map(fn (string $p) => ltrim($to.'/'.basename($p), '/'), $conflicts);
            if ($targets !== [] && $this->run('delete', ['paths' => $targets]) === null) {
                return;
            }
        }
        if ($paths === []) {
            $this->transfer = '';
            $this->selected = [];
            $this->dispatch('toast', message: __('Nothing was done: every item already exists in the target folder.'));

            return;
        }
        $this->finishTransfer($paths, $to, $skipped);
    }

    /**
     * 目标文件夹中已存在的同名条目（返回其源路径）。与源同目录的
     * 不算冲突：复制会自动改名，移动会跳过。
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function transferConflicts(array $paths, string $to): array
    {
        if ($paths === []) {
            return [];
        }
        $res = $this->run('list', ['path' => $to]);
        if ($res === null) {
            // 目标不存在等问题仍由复制/移动本身报告。
            return [];
        }
        $existing = [];
        foreach (($res['entries'] ?? []) as $entry) {
            $existing[(string) ($entry['name'] ?? '')] = true;
        }
        $conflicts = [];
        foreach ($paths as $p) {
            if ($this->cleanPath(dirname($p)) !== $to && isset($existing[basename($p)])) {
                $conflicts[] = $p;
            }
        }

        return $conflicts;
    }

    /**
     * @param  list<string>  $paths
     */
    private function finishTransfer(array $paths, string $to, int $skipped = 0): void
    {
        $kind = $this->transfer;
        $res = $this->run($kind, ['paths' => $paths, 'to' => $to], 600);
        if ($res === null) {
            return;
        }
        $this->transfer = '';
        $this->selected = [];
        // 选择了跳过同名项时，在结果里说明数量。
        $note = $skipped > 0 ? ' '.__(':skipped existing item skipped.|:skipped existing items skipped.', ['skipped' => $skipped]) : '';
        if ($kind === 'move') {
            $moved = $res['moved'] ?? [];
            $this->undoToast(__(':moved item moved: /:to|:moved items moved: /:to', ['moved' => count($moved), 'to' => $to]).$note, 'undoMove', [$moved]);
        } else {
            $copied = $res['copied'] ?? [];
            $this->undoToast(__(':copied item copied: /:to|:copied items copied: /:to', ['copied' => count($copied), 'to' => $to]).$note, 'remove', [$copied]);
        }
    }

    /**
     * @param  list<array{from: string, to: string}>  $moved
     */
    public function undoMove(array $moved): void
    {
        foreach ($moved as $m) {
            $dir = dirname($m['from']);
            if ($this->run('move', ['paths' => [$m['to']], 'to' => $dir === '.' ? '' : $dir]) === null) {
                return;
            }
        }
        $this->dispatch('toast', message: __('Undone.'));
    }

    // --- 权限 ---

    public function openPermissions(?string $path = null, ?string $mode = null): void
    {
        $this->targets = $path !== null ? [$path] : array_values($this->selected);
        if ($this->targets === []) {
            return;
        }
        $this->resetValidation();
        $this->permMode = $mode ?? '644';
        $this->recursive = false;
        $this->dirMode = '755';
        $this->fileMode = '644';
        $this->permOpen = true;
    }

    public function chmod(): void
    {
        foreach (['permMode', 'dirMode', 'fileMode'] as $field) {
            if (($field === 'permMode' || $this->recursive) && ! preg_match('/^[0-7]{3}$/', $this->{$field})) {
                $this->addError($field, __('Write three digits, for example 644.'));

                return;
            }
        }
        $res = $this->run('chmod', ['paths' => $this->targets, 'mode' => $this->permMode, 'recursive' => $this->recursive, 'dir_mode' => $this->dirMode, 'file_mode' => $this->fileMode], 600);
        if ($res === null) {
            return;
        }
        $this->permOpen = false;
        $this->unselectTargets();
        if ($this->recursive) {
            $this->dispatch('toast', message: trans_choice('Permissions changed (:count item).|Permissions changed (:count items).', (int) ($res['changed'] ?? 0)));
        } else {
            $this->undoToast(__('Permissions set to :perm_mode.', ['perm_mode' => $this->permMode]), 'undoChmod', [$res['before'] ?? []]);
        }
    }

    /**
     * @param  array<string, string>  $before
     */
    private function unselectTargets(): void
    {
        $this->selected = array_values(array_diff($this->selected, $this->targets));
        $this->targets = [];
    }

    public function undoChmod(array $before): void
    {
        foreach ($before as $path => $mode) {
            if ($this->run('chmod', ['paths' => [$path], 'mode' => $mode]) === null) {
                return;
            }
        }
        $this->dispatch('toast', message: __('Undone.'));
    }

    // --- 压缩包 ---

    public function openCompress(): void
    {
        if ($this->selected === []) {
            return;
        }
        $this->resetValidation();
        $first = basename($this->selected[0]);
        $this->archiveName = count($this->selected) === 1 ? $first : (basename($this->path) ?: 'arsiv');
        $this->archiveFormat = 'zip';
        $this->compressOpen = true;
    }

    public function compress(): void
    {
        $name = trim($this->archiveName);
        if ($name === '' || str_contains($name, '/')) {
            $this->addError('archiveName', __('Write a name; "/" cannot be used.'));

            return;
        }
        $res = $this->run('compress', ['path' => $this->path, 'paths' => array_values($this->selected), 'name' => $name, 'format' => $this->archiveFormat === 'tar.gz' ? 'tar.gz' : 'zip'], 1800);
        if ($res === null) {
            return;
        }
        $this->compressOpen = false;
        $this->selected = [];
        $this->undoToast(__('Archive created: :path', ['path' => basename($res['path'])]), 'remove', [[$res['path']]]);
    }

    public function openExtract(string $path): void
    {
        $this->resetValidation();
        $this->extractPath = $path;
        $dir = dirname($path);
        $this->extractTo = $dir === '.' ? '' : $dir;
        $this->extractOverwrite = false;
    }

    public function extract(): void
    {
        $res = $this->run('extract', ['path' => (string) $this->extractPath, 'to' => $this->cleanPath($this->extractTo), 'overwrite' => $this->extractOverwrite], 1800);
        if ($res === null) {
            return;
        }
        $this->extractPath = null;
        $this->dispatch('toast', message: $this->extractOverwrite ? trans_choice(':count item extracted; overwritten files are in the trash.|:count items extracted; overwritten files are in the trash.', (int) ($res['entries'] ?? 0)) : trans_choice(':count item extracted.|:count items extracted.', (int) ($res['entries'] ?? 0)));
    }

    // --- 上传与编辑器（由页面脚本调用） ---

    /**
     * 上传之后：撤销会删除新文件，并恢复被它们替换的文件。
     *
     * @param  list<string>  $paths
     * @param  list<string>  $replaced  回收站 ID
     */
    public function uploaded(array $paths, array $replaced): void
    {
        $count = count($paths);
        if ($count === 0) {
            return;
        }
        $this->undoToast($count === 1 ? __(':name uploaded.', ['name' => basename($paths[0])]) : trans_choice(':count file uploaded.|:count files uploaded.', $count), 'undoUpload', [$paths, $replaced]);
        // 上传会立即进行 Web Shell 检查；完整扫描每周运行一次。
        $findings = app(Scans::class)->scanUploads($this->site(), array_values(array_slice($paths, 0, 200)));
        $this->flagged = $findings === [] ? null : array_values(array_unique(array_map(fn ($f) => $f->path, $findings)));
    }

    /**
     * @param  list<string>  $paths
     * @param  list<string>  $replaced
     */
    public function undoUpload(array $paths, array $replaced): void
    {
        if ($this->run('delete', ['paths' => array_values($paths)]) === null) {
            return;
        }
        if ($replaced !== [] && $this->run('trash.restore', ['ids' => array_values($replaced)]) === null) {
            return;
        }
        $this->dispatch('toast', message: __('Undone.'));
    }

    public function saved(string $path, string $trash): void
    {
        if ($trash === '') {
            $this->dispatch('toast', message: __(':path saved.', ['path' => basename($path)]));

            return;
        }
        $this->undoToast(__(':path saved.', ['path' => basename($path)]), 'restoreTrash', [[$trash]]);
    }

    public function render(): View
    {
        $site = $this->site();
        $entries = [];
        $truncated = false;
        $error = null;
        try {
            $res = app(FileManager::class)->call($site, 'list', ['path' => $this->path]);
            $entries = $res['entries'] ?? [];
            $truncated = (bool) ($res['truncated'] ?? false);
        } catch (AgentException $e) {
            $error = FileManager::message($e);
        }
        $q = Str::lower(trim($this->search));
        if ($q !== '' && $this->results === null) {
            $entries = array_values(array_filter($entries, fn ($e) => str_contains(Str::lower($e['name']), $q)));
        }
        $trash = [];
        if ($this->trashOpen) {
            try {
                $trash = app(FileManager::class)->call($site, 'trash.list')['items'] ?? [];
            } catch (AgentException $e) {
                $trash = [];
            }
        }
        $customer = $site->customer();
        $disk = $customer ? app(Quotas::class)->report($customer)['disk'] : null;

        return view('livewire.sites.files', [
            'site' => $site,
            'root' => FileManager::root($site),
            'entries' => $this->results ?? $entries,
            'searching' => $this->results !== null,
            'truncated' => $this->results !== null ? $this->resultsTruncated : $truncated,
            'error' => $error,
            'trash' => $trash,
            'disk' => $disk,
            'ftpCount' => FtpAccount::where('site_id', $site->id)->count(),
            'date' => fn (int $t) => Date::createFromTimestamp($t)->timezone(config('cpx.timezone'))->format('Y-m-d H:i'),
        ])->title(__('File Manager · :domain · Cpx', ['domain' => $site->domain]));
    }
}
