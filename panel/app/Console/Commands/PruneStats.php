<?php

namespace App\Console\Commands;

use App\Services\Stats\StatsRetention;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 每晚运行：删除超过保留时间的统计数据，并保留已结束日期的最高值。
 */
#[Signature('cpx:stats-prune')]
#[Description('Drop old statistics and keep the top values of finished days')]
class PruneStats extends Command
{
    public function handle(StatsRetention $retention): int
    {
        $this->info(__(':prune row cleaned up.|:prune rows cleaned up.', ['prune' => $retention->prune()]));

        return self::SUCCESS;
    }
}
