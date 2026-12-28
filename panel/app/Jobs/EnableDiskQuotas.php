<?php

namespace App\Jobs;

use App\Services\Agent\AgentException;
use App\Services\Customers\DiskQuotas;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 为服务器开启磁盘配额（Settings → Server）。
 * 在磁盘已满时统计每个文件可能需要数分钟，因此放在此处运行，
 * 页面通过 DiskQuotas::ENABLING 跟踪状态。
 */
class EnableDiskQuotas implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function handle(DiskQuotas $quotas): void
    {
        try {
            $quotas->enable();
        } catch (AgentException) {
            // 原因保存在 DiskQuotas::ERROR 中供页面读取。
        }
    }
}
