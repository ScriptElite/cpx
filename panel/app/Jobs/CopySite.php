<?php

namespace App\Jobs;

use App\Models\SiteCopy;
use App\Services\Sites\SiteCopies;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 为站点创建预发布副本、从线上站点将其更新到最新，或将其发布
 * （SiteCopies）。与备份一样，它运行在 "backups" 队列上，
 * 排在正在进行的备份或恢复之后，因为 agent 一次只复制一个站点。
 */
class CopySite implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 43400;

    public function __construct(public SiteCopy $copy)
    {
        $this->onConnection('backups')->onQueue('backups');
    }

    public function handle(SiteCopies $copies): void
    {
        $copy = $this->copy->fresh();
        if ($copy === null || $copy->status !== 'queued') {
            return;
        }
        $copies->run($copy);
    }

    public function failed(?Throwable $e): void
    {
        $copy = $this->copy->fresh();
        if ($copy !== null && $copy->isBusy()) {
            $copy->update(['status' => 'failed', 'error' => $e?->getMessage(), 'finished_at' => now()]);
        }
    }
}
