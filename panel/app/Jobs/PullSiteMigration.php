<?php

namespace App\Jobs;

use App\Models\SiteMigration;
use App\Services\Migrations\SiteMigrations;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 在 "backups" 队列上通过 SSH 从旧服务器复制一个 Plesk 订阅，
 * 因此它绝不会与备份、恢复或迁移同时运行。
 */
class PullSiteMigration implements ShouldQueue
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
        if ($migration === null || $migration->status !== 'pulling') {
            return;
        }
        $migrations->pull($migration);
    }

    public function failed(?Throwable $e): void
    {
        $migration = $this->migration->fresh();
        if ($migration !== null) {
            app(SiteMigrations::class)->failRunning($migration, $e?->getMessage() ?? __('The copy stopped halfway.'));
        }
    }
}
