<?php

namespace App\Console\Commands;

use App\Services\Tuning\Optimization;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每小时运行：为优化建议（服务 → 优化）测量数据库服务器，并在
 * AI 的说明发生变化时更新它们。
 */
#[Signature('cpx:tuning-measure')]
#[Description('Measure the database servers for optimization suggestions')]
class MeasureDatabaseServers extends Command
{
    public function handle(Optimization $optimization): int
    {
        foreach ($optimization->measureAll() as $unit => $result) {
            $this->line("{$unit}: {$result}");
        }

        return self::SUCCESS;
    }
}
