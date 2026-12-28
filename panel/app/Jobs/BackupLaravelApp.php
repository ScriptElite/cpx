<?php

namespace App\Jobs;

use App\Models\LaravelBackup;
use App\Services\Laravel\Backups;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 通过 agent 备份 Laravel 应用，agent 会把进度写入该备份的运行日志。
 */
class BackupLaravelApp implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 7350;

    public function __construct(public LaravelBackup $backup) {}

    public function handle(Backups $backups): void
    {
        $backup = $this->backup->fresh('app.site.systemUser');
        if ($backup === null || $backup->status !== 'running' || $backup->finished_at !== null) {
            return;
        }
        $backups->take($backup);
    }

    public function failed(?Throwable $e): void
    {
        $backup = $this->backup->fresh();
        if ($backup !== null && $backup->status === 'running') {
            $backup->update(['status' => 'failed', 'error' => $e?->getMessage() ?? __('The backup was interrupted.'), 'finished_at' => now()]);
        }
    }
}
