<?php

namespace App\Console\Commands;

use App\Services\Security\Scans;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每周日晚上运行：扫描每个站点和服务器设置。--now 会在本进程中
 * 直接运行扫描，而不是将其加入队列。
 */
#[Signature('cpx:security-scan {--now : Run the scan in this process}')]
#[Description('Scan every site and the server for security problems')]
class ScheduledSecurityScan extends Command
{
    public function handle(Scans $scans): int
    {
        $scan = $scans->start(null, 'schedule');
        if (is_string($scan)) {
            $this->warn($scan);

            return self::SUCCESS;
        }
        if ($this->option('now')) {
            $scans->run($scan->fresh());
            $scan->refresh();
            $this->info(__('Scan finished: :files files, :count findings.', ['files' => $scan->files, 'count' => $scan->findings()->count()]));

            return $scan->status === 'failed' ? self::FAILURE : self::SUCCESS;
        }
        $this->info(__('Scan queued.'));

        return self::SUCCESS;
    }
}
