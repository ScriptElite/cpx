<?php

namespace App\Console\Commands;

use App\Services\Updates\Updates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器运行：在选定的通道上查找更新的 Cpx 版本，并记录已完成的更新
 * 是如何结束的。不会安装任何内容；管理员会从“更新”页面启动更新。
 */
#[Signature('cpx:update-check')]
#[Description('Check for newer Cpx releases')]
class CheckCpxUpdates extends Command
{
    public function handle(Updates $updates): int
    {
        $updates->reconcile();
        $status = $updates->check();
        if (is_string($status)) {
            $this->warn($status);

            return self::FAILURE;
        }
        $release = $updates->available($status);
        $this->info($release ? __('Cpx :version is ready.', ['version' => $release['version']]) : __('Cpx is up to date.'));

        return self::SUCCESS;
    }
}
