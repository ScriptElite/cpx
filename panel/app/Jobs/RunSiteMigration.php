<?php

namespace App\Jobs;

use App\Models\SiteMigration;
use App\Services\Migrations\SiteMigrations;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 在 "backups" 队列上从其他面板（cPanel）迁移账户，
 * 因此它绝不会与备份或还原同时运行。
 */
class RunSiteMigration implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 43400;

    public function __construct(public SiteMigration $migration)
    {
        $this->onConnection('backups')->onQueue('backups');
    }

    public function handle(SiteMigrations $migrations): void
    {
        $migration = $this->migration->fresh();
        if ($migration === null || $migration->status !== 'queued') {
            return;
        }
        $migrations->run($migration);
    }

    public function failed(?Throwable $e): void
    {
        $migration = $this->migration->fresh();
        if ($migration !== null) {
            app(SiteMigrations::class)->failRunning($migration, $e?->getMessage() ?? __('The move stopped halfway.'));
        }
    }
}
