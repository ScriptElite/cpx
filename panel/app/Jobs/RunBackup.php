<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Services\Backups\Backups;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 通过 agent 执行整机或站点备份，agent 会把进度写入该备份的运行日志。
 * 在 "backups" 队列上运行，因此耗时较长的备份不会阻塞面板的其他工作。
 */
class RunBackup implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 43400;

    public function __construct(public Backup $backup)
    {
        $this->onConnection('backups')->onQueue('backups');
    }

    public function handle(Backups $backups): void
    {
        $backup = $this->backup->fresh('target');
        if ($backup === null || $backup->status !== 'queued') {
            return;
        }
        $backups->take($backup);
    }

    public function failed(?Throwable $e): void
    {
        $backup = $this->backup->fresh();
        if ($backup !== null && $backup->isRunning()) {
            app(Backups::class)->abandon($backup, $e?->getMessage());
        }
    }
}
