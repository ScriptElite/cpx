<?php

namespace App\Jobs;

use App\Models\PanelUpdate;
use App\Services\Updates\Updates;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 先对面板做备份，然后把更新（或回滚）交给 agent，之后由 agent 自行继续：
 * 它会在过程中重启本工作进程。
 */
class RunPanelUpdate implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 7300;

    public function __construct(public PanelUpdate $update) {}

    public function handle(Updates $updates): void
    {
        $update = $this->update->fresh('user');
        if ($update === null || $update->status !== 'queued') {
            return;
        }
        $updates->begin($update);
    }

    public function failed(?Throwable $e): void
    {
        $update = $this->update->fresh();
        if ($update !== null && in_array($update->status, ['queued', 'backing_up'], true)) {
            $update->update(['status' => 'failed', 'error' => $e?->getMessage() ?: __('The update could not be started.'), 'finished_at' => now()]);
        }
    }
}
