<?php

namespace App\Console\Commands;

use App\Services\Agent\AgentException;
use App\Services\Customers\DiskQuotas;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每五分钟运行：根据客户的用量和限额设置每个账户的磁盘限额，
 * 并在磁盘将满或已清空时重新拒收或接收邮件。曾经开启后又关闭的配额
 * （重启进入没有配额模块的内核）会被重新开启。
 */
#[Signature('cpx:disk-quota')]
#[Description('Apply customers\' disk limits as file system quotas')]
class SyncDiskQuotas extends Command
{
    public function handle(DiskQuotas $quotas): int
    {
        try {
            if ($quotas->broken() && ! $quotas->enabling() && ($quotas->refreshStatus()['state'] ?? null) === 'off') {
                $this->warn('Disk quotas went off; turning them on again.');
                $quotas->enable();
            } else {
                $quotas->sync();
            }
        } catch (AgentException $e) {
            $this->warn('Agent unavailable: '.($e->reason ?: $e->getMessage()));

            return self::FAILURE;
        }
        $state = $quotas->status()['state'] ?? 'unknown';
        $this->info($quotas->enforcing() ? __('Disk quotas applied.') : __('Disk quotas are not enforced (:state).', ['state' => $state]));

        return self::SUCCESS;
    }
}
