<?php

namespace App\Console\Commands;

use App\Models\Backup;
use App\Services\Backups\Backups;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每五分钟运行：在到期时启动整机备份，应用保留策略，并删除从
 * 目标取回且不再需要的副本。
 */
#[Signature('cpx:backups')]
#[Description('Take the scheduled whole-server backup and apply retention')]
class ScheduledBackups extends Command
{
    public function handle(Backups $backups): int
    {
        if ($backups->due(now())) {
            $result = $backups->startServer(null, 'scheduled');
            $this->info($result instanceof Backup ? "Backup {$result->key} started." : $result);
        }
        if (! $backups->busy()) {
            $backups->prune();
            $backups->dropCaches();
        }

        return self::SUCCESS;
    }
}
