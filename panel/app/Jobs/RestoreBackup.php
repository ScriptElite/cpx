<?php

namespace App\Jobs;

use App\Models\BackupRestore;
use App\Services\Backups\Restores;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 从备份归档还原站点（先备份其当前状态），在 "backups" 队列上运行。
 */
class RestoreBackup implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 43400;

    public function __construct(public BackupRestore $restore)
    {
        $this->onConnection('backups')->onQueue('backups');
    }

    public function handle(Restores $restores): void
    {
        $restore = $this->restore->fresh();
        if ($restore === null || $restore->status !== 'queued') {
            return;
        }
        $restores->run($restore);
    }

    public function failed(?Throwable $e): void
    {
        $restore = $this->restore->fresh();
        if ($restore !== null && $restore->isRunning()) {
            $restore->update(['status' => 'failed', 'error' => $e?->getMessage() ?? __('The restore was interrupted.'), 'finished_at' => now()]);
        }
    }
}
