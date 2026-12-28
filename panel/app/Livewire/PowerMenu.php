<?php

namespace App\Livewire;

use App\Jobs\RestartPanelServices;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use Livewire\Component;

/**
 * 右上角快捷操作：重启面板与重启服务器。仅完整管理员可见；
 * 面板服务的重启放入队列执行，避免中断当前请求。
 */
class PowerMenu extends Component
{
    public function render()
    {
        return view('livewire.power-menu');
    }

    /**
     * 重启面板自身的服务（cpx-web 与 cpx-php）。交给队列执行，
     * 当前请求正常返回后提示前端重载。
     */
    public function restartPanel(): void
    {
        if (! auth()->user()?->isFullAdmin()) {
            $this->dispatch('toast', message: __('Only full administrators can do this.'));

            return;
        }

        RestartPanelServices::dispatch();
        $this->dispatch('panel-restarting');
    }

    /**
     * 重启服务器：agent 会安排在一分钟后执行。
     */
    public function restartServer(): void
    {
        if (! auth()->user()?->isFullAdmin()) {
            $this->dispatch('toast', message: __('Only full administrators can do this.'));

            return;
        }

        try {
            app(AgentClient::class)->call('system.reboot', [], 30);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: $e instanceof AgentUnavailableException
                ? __('The server agent cannot be reached.')
                : __('The server could not be restarted: :reason', ['reason' => $e->reason]));

            return;
        }

        $this->dispatch('server-restarting');
    }
}
