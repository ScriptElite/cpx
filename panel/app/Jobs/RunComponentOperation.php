<?php

namespace App\Jobs;

use App\Models\ComponentOperation;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Components\Components;
use App\Services\Components\SystemPackages;
use App\Services\Security\Waf;
use App\Services\Settings\PanelSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 通过 agent 安装、更新或移除组件。agent 会把每个步骤写入该操作的运行日志，
 * 并在安装失败时回滚；本任务记录最终结果。
 *
 * 将数据库服务器升级到新的主版本会先转储每个数据库，可能运行数小时：
 * 它会进入 "backups" 队列，因此绝不会与备份或还原同时运行。
 */
class RunComponentOperation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public ComponentOperation $operation)
    {
        if ($operation->action === 'upgrade') {
            $this->timeout = 43400;
            $this->onConnection('backups')->onQueue('backups');
        }
        if ($operation->component === SystemPackages::COMPONENT) {
            // apt 可能先等待 unattended-upgrades 完成。
            $this->timeout = 3700;
        }
    }

    public function handle(AgentClient $agent, Components $components): void
    {
        $op = $this->operation->fresh();
        if ($op === null || $op->status !== 'queued') {
            return;
        }
        $op->update(['status' => 'running']);
        $params = ['id' => $op->component, 'run' => $op->run];
        $database = in_array($op->component, ['mysql', 'mariadb', 'postgresql'], true);
        if ($database) {
            $params += app(PanelSettings::class)->managerSetupParams();
            if (in_array($op->action, ['install', 'upgrade'], true) && $op->detail) {
                $params['version'] = $op->detail;
            }
        }
        if ($op->component === SystemPackages::COMPONENT) {
            $method = 'packages.upgrade';
            $params = ['run' => $op->run, 'packages' => $op->packages ?? []];
        } elseif (str_starts_with($op->action, 'ext-')) {
            $method = 'component.extension';
            $params = ['version' => substr($op->component, 3), 'name' => (string) $op->detail, 'remove' => $op->action === 'ext-remove', 'run' => $op->run];
        } else {
            $method = 'component.'.$op->action;
        }
        try {
            $agent->call($method, $params, match (true) {
                $op->component === SystemPackages::COMPONENT => config('cpx.agent.packages_timeout'),
                $op->action === 'upgrade' => config('cpx.agent.upgrade_timeout'),
                default => config('cpx.agent.component_timeout'),
            });
        } catch (AgentException $e) {
            $op->update(['status' => 'failed', 'error' => $e->reason, 'finished_at' => now()]);
            $components->statuses();
            $components->recorded($op);

            return;
        }
        $op->update(['status' => 'succeeded', 'error' => null, 'finished_at' => now()]);
        $components->statuses();
        $components->recorded($op);
        // 移除 ModSecurity 会把站点自身的 WAF 设置从服务器上清除；
        // 重新安装会将其恢复。
        if ($op->component === 'modsecurity' && $op->action === 'install') {
            app(Waf::class)->syncAll();
        }
    }

    /**
     * 任务终止或超时（被杀掉的工作进程的任务会在重试时在此结束）。
     * agent 可能已经完成：以其运行日志为准。
     */
    public function failed(?\Throwable $e): void
    {
        $op = $this->operation->fresh();
        if ($op === null || ! $op->isRunning()) {
            return;
        }
        $reason = $e?->getMessage() ?: __('The operation was interrupted.');
        if (! app(Components::class)->settle($op, $reason)) {
            $op->update(['status' => 'failed', 'error' => $reason, 'finished_at' => now()]);
        }
    }
}
