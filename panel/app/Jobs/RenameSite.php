<?php

namespace App\Jobs;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Models\SiteRename;
use App\Services\Sites\SiteRenames;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 更改站点的域名（更改域名）。若要求先备份，则在 "backups" 队列上运行，
 * 排在正在进行的备份或还原之后。
 */
class RenameSite implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 43400;

    public function __construct(public SiteRename $rename, bool $backup = false)
    {
        if ($backup) {
            $this->onConnection('backups')->onQueue('backups');
        }
    }

    public function handle(SiteRenames $renames): void
    {
        $rename = $this->rename->fresh();
        if ($rename !== null && $rename->status === 'queued') {
            $renames->run($rename);
        }
    }

    /**
     * 工作进程在重命名完成前停止（例如面板更新）：若站点当时正在迁移，
     * agent 已将其复原，因此它保留旧名称。
     */
    public function failed(?Throwable $e): void
    {
        $rename = $this->rename->fresh();
        if ($rename === null || ! $rename->isRunning()) {
            return;
        }
        $rename->update(['status' => 'failed', 'error' => __('The domain change was interrupted: :error', ['error' => $e?->getMessage() ?: __('unknown error')]), 'finished_at' => now()]);
        $site = Site::find($rename->site_id);
        if ($site !== null && $site->status === SiteStatus::Renaming) {
            $site->update(['status' => SiteStatus::Active]);
        }
    }
}
