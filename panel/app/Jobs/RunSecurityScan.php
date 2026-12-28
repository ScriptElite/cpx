<?php

namespace App\Jobs;

use App\Models\SecurityScan;
use App\Services\Security\Scans;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 运行安全扫描。服务器扫描会读取每个站点的每个文件，
 * 因此在备份所用的长任务队列上运行。
 */
class RunSecurityScan implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 43400;

    public function __construct(public SecurityScan $scan)
    {
        $this->onConnection('backups')->onQueue('backups');
    }

    public function handle(Scans $scans): void
    {
        $scan = $this->scan->fresh();
        if ($scan === null || $scan->status !== 'queued') {
            return;
        }
        $scans->run($scan);
    }

    public function failed(?Throwable $e): void
    {
        $scan = $this->scan->fresh();
        if ($scan !== null && $scan->isRunning()) {
            $scan->update(['status' => 'failed', 'error' => $e?->getMessage() ?: __('The scan was interrupted.'), 'finished_at' => now()]);
        }
    }
}
