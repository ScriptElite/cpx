<?php

namespace App\Console\Commands;

use App\Services\Queue\RunningJobs;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每分钟运行：将运行过程中 worker 已停止的队列任务标记为失败，
 * 使其正在执行的操作显示为失败并可重新启动（参见 RunningJobs）。
 */
#[Signature('cpx:jobs-recover')]
#[Description('Fail the jobs a stopped queue worker left behind')]
class RecoverJobs extends Command
{
    public function handle(RunningJobs $jobs): int
    {
        $n = $jobs->recover();
        $this->info("{$n} interrupted jobs failed.");

        return self::SUCCESS;
    }
}
