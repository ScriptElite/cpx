<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Services\Backups\Backups;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 在“撤销”窗口结束后，从服务器及其目标位置移除已删除的备份。
 */
class PurgeBackup implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public Backup $backup) {}

    public function handle(Backups $backups): void
    {
        $backup = $this->backup->fresh('target');
        if ($backup !== null && $backup->status === 'deleted') {
            $backups->purge($backup);
        }
    }
}
