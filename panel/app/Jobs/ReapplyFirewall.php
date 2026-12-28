<?php

namespace App\Jobs;

use App\Services\Agent\AgentException;
use App\Services\Security\Firewall;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * 根据已保存的设置重新写入端口防火墙规则。邮件和 DNS 的就绪规则
 * 取决于这些服务器是否已配置，因此当其中之一被配置时必须重新写入
 * 规则：在邮件服务器之前开启的防火墙会让 25、465、587、110、995、
 * 143 和 993 端口保持关闭，来自其他服务器的邮件从未到达。
 */
class ReapplyFirewall implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    /** 任务从未运行的锁会在十分钟后停止阻塞。 */
    public int $uniqueFor = 600;

    public function handle(Firewall $firewall): void
    {
        try {
            $firewall->reapply();
        } catch (AgentException $e) {
            Log::warning('Firewall rules not applied again: '.$e->getMessage());
            $this->release($this->backoff);
        }
    }
}
