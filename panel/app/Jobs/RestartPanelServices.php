<?php

namespace App\Jobs;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 在后台重启面板自身的服务（cpx-web 与 cpx-php）。由独立的队列进程执行，
 * 因此重启 cpx-php 不会中断发起请求的 PHP 进程，前端能正常收到响应并重载。
 */
class RestartPanelServices implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(AgentClient $agent): void
    {
        foreach (['cpx-web', 'cpx-php'] as $unit) {
            try {
                $agent->call('service.action', ['unit' => $unit, 'action' => 'restart'], 20);
            } catch (AgentException) {
                // 单个服务重启失败不阻塞另一个；面板很快会自行恢复。
            }
        }
    }
}
