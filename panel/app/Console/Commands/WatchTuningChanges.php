<?php

namespace App\Console\Commands;

use App\Services\Tuning\Tuner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每分钟运行：应用等待维护窗口的优化变更，并观察刚刚应用的变更，
 * 在服务器出现问题时将其回滚。
 */
#[Signature('cpx:tuning')]
#[Description('Apply scheduled optimization changes and watch applied ones')]
class WatchTuningChanges extends Command
{
    public function handle(Tuner $tuner): int
    {
        $tuner->tick();

        return self::SUCCESS;
    }
}
