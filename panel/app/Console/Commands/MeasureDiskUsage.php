<?php

namespace App\Console\Commands;

use App\Services\Agent\AgentException;
use App\Services\Customers\DiskQuotas;
use App\Services\Customers\Usage;
use App\Services\Databases\Databases;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器运行：记录每个账户主目录和每个数据库占用的磁盘空间，用于
 * 客户的磁盘配额。
 */
#[Signature('cpx:disk-usage')]
#[Description('Record the disk usage of every account and database')]
class MeasureDiskUsage extends Command
{
    public function handle(Usage $usage, Databases $databases, DiskQuotas $quotas): int
    {
        try {
            $count = $usage->measureDisk();
            $dbs = $databases->measure();
            // 数据库大小变化会影响文件可用的剩余空间。
            $quotas->sync();
        } catch (AgentException $e) {
            $this->warn('Agent unavailable: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info(__('Disk usage updated for :count account and :dbs databases.|Disk usage updated for :count accounts and :dbs databases.', ['count' => $count, 'dbs' => $dbs]));

        return self::SUCCESS;
    }
}
