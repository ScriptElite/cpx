<?php

namespace App\Livewire\Security;

use App\Models\SecurityFinding;
use App\Services\Agent\AgentException;
use App\Services\Security\Scans;
use Illuminate\Database\Eloquent\Builder;

/**
 * 修复、忽略和撤销安全扫描发现的问题，供列出这些问题的页面使用。
 * 每个页面会将发现项限制在其用户可操作的范围内。
 */
trait HandlesFindings
{
    /** 勾选的发现项，用于批量修复或忽略。 @var list<int|string> */
    public array $selected = [];

    /**
     * 此页面可以处理的发现项。
     *
     * @return Builder<SecurityFinding>
     */
    abstract protected function findingScope(): Builder;

    /** 勾选或取消勾选本页的全部发现项。 */
    public function toggleSelectedPage(bool $on, array $ids): void
    {
        $ids = array_map('intval', $ids);
        $current = array_map('intval', $this->selected);
        $this->selected = $on
            ? array_values(array_unique(array_merge($current, $ids)))
            : array_values(array_diff($current, $ids));
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    /** 批量修复勾选的未解决项，与单项修复相同，每一项都可撤销。 */
    public function fixSelectedFindings(Scans $scans): void
    {
        $this->fixEveryFinding('repair', $scans, $this->selected);
    }

    /** 批量忽略勾选的未解决项。 */
    public function ignoreSelectedFindings(Scans $scans): void
    {
        $ids = array_map('intval', $this->selected);
        if ($ids === []) {
            return;
        }
        $count = $this->findingScope()->whereIn('id', $ids)->where('status', 'open')->whereNotNull('site_id')
            ->update(['status' => 'ignored', 'resolved_by' => auth()->id(), 'resolved_at' => now()]);
        Scans::forget();
        $this->selected = [];
        $this->dispatch('toast', message: $count === 0
            ? __('There are no findings that this action can process.')
            : __('Bulk ignore finished: :done findings ignored.', ['done' => $count]));
    }

    public function fixFinding(int $id, string $action, Scans $scans): void
    {
        $finding = $this->findingScope()->with('site.systemUser')->find($id);
        if ($finding === null || ! array_key_exists($action, SecurityFinding::FIXES)) {
            return;
        }
        try {
            $scans->fix($finding, $action, auth()->user());
        } catch (AgentException $e) {
            $this->dispatch('toast', message: Scans::message($e));

            return;
        }
        $done = SecurityFinding::FIXES[$action][1];
        $this->dispatch('toast',
            message: $action === 'quarantine' ? __(':done; the file waits in the File Manager\'s trash for :quarantine_days days.', ['done' => $done, 'quarantine_days' => Scans::QUARANTINE_DAYS]) : $done.'.',
            source: $this->getId(),
            undo: ['method' => 'undoFinding', 'args' => [$finding->id]],
        );
    }

    public function undoFinding(int $id, Scans $scans): void
    {
        $finding = $this->findingScope()->with('site.systemUser')->find($id);
        if ($finding === null) {
            return;
        }
        try {
            $scans->undo($finding);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: Scans::message($e));

            return;
        }
        $this->dispatch('toast', message: __('Fix undone.'));
    }

    public function ignoreFinding(int $id, Scans $scans): void
    {
        $finding = $this->findingScope()->find($id);
        if ($finding === null) {
            return;
        }
        $scans->ignore($finding, auth()->user());
        $this->dispatch('toast', message: __('Finding ignored; it is not shown in later scans either.'), source: $this->getId(),
            undo: ['method' => 'reopenFinding', 'args' => [$finding->id]]);
    }

    /**
     * 一键修复所有可自动处理的未解决项，包括其他分页。
     * 权限和所有者的汇总项会在服务器上递归处理其余条目。
     */
    public function fixAllFindings(Scans $scans): void
    {
        $this->fixEveryFinding('repair', $scans);
    }

    /** 一键删除：与单项删除相同，文件移入回收站，可以恢复。 */
    public function deleteAllFindings(Scans $scans): void
    {
        $this->fixEveryFinding('delete', $scans);
    }

    /**
     * @param  list<int|string>  $only  为空时处理整个范围
     */
    private function fixEveryFinding(string $operation, Scans $scans, array $only = []): void
    {
        $done = 0;
        $failed = 0;
        $findings = $this->findingScope()->with('site.systemUser')->where('status', 'open')->whereNotNull('site_id')
            ->when($only !== [], fn ($q) => $q->whereIn('id', array_map('intval', $only)))
            ->get();
        foreach ($findings as $finding) {
            if ($finding->site === null) {
                continue;
            }
            $fixes = $finding->fixes ?? [];
            $action = $operation === 'delete' ? 'quarantine' : ($fixes[0] ?? null);
            if ($action === null || ! in_array($action, $fixes, true)) {
                continue;
            }
            try {
                $scans->fix($finding, $action, auth()->user());
                $done += $operation === 'repair' ? max(1, (int) $finding->count) : 1;
            } catch (AgentException) {
                $failed++;
            }
        }
        if ($done === 0 && $failed === 0) {
            $this->selected = [];
            $this->dispatch('toast', message: __('There are no findings that this action can process.'));

            return;
        }
        $message = $operation === 'repair'
            ? __('Bulk repair finished: :done items fixed.', ['done' => $done])
            : __('Bulk deletion finished: :done files moved to the trash.', ['done' => $done]);
        if ($failed > 0) {
            $message .= ' '.__(':failed items could not be processed; try them individually.', ['failed' => $failed]);
        } else {
            $this->selected = [];
        }
        $this->dispatch('toast', message: $message);
        $this->resetPage();
    }

    /** 一键忽略当前范围内的全部未解决项；服务器设置项仍需管理员处理。 */
    public function ignoreAllFindings(Scans $scans): void
    {
        $query = $this->findingScope()->where('status', 'open')->whereNotNull('site_id');
        $count = $query->count();
        if ($count === 0) {
            $this->dispatch('toast', message: __('There are no findings that this action can process.'));

            return;
        }
        $query->update(['status' => 'ignored', 'resolved_by' => auth()->id(), 'resolved_at' => now()]);
        Scans::forget();
        $this->selected = [];
        $this->dispatch('toast', message: __('Bulk ignore finished: :done findings ignored.', ['done' => $count]));
        $this->resetPage();
    }

    public function reopenFinding(int $id, Scans $scans): void
    {
        $finding = $this->findingScope()->find($id);
        if ($finding !== null) {
            $scans->reopen($finding);
        }
    }
}
