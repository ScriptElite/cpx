<?php

namespace App\Console\Commands;

use App\Services\Stats\ServerHistory;
use App\Services\Stats\StatsRetention;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 每小时运行：将服务器的分钟样本汇总为小时数据行，并避免当日的排行榜
 * 无限增长（例如拥有大量不同地址的站点）。
 */
#[Signature('cpx:stats-rollup')]
#[Description('Roll the server\'s last hour up and trim today\'s top lists')]
class RollupStats extends Command
{
    public function handle(ServerHistory $history, StatsRetention $retention): int
    {
        $hours = $history->rollup();
        $folded = $retention->fold(now(config('cpx.timezone'))->subDay()->toDateString(), 200, 1000);
        $this->info(__(':hours hour added, :folded rows merged.|:hours hours added, :folded rows merged.', ['hours' => $hours, 'folded' => $folded]));

        return self::SUCCESS;
    }
}
