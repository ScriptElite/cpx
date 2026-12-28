<?php

namespace App\Services\Laravel;

use App\Models\LaravelApp;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * 应用的队列 worker、调度器和长时间运行的进程（Horizon、
 * Octane、Reverb 及自定义进程），即 agent 写入的 systemd 单元。
 */
class Processes
{
    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 让服务器只运行该应用恰好需要的 worker、进程，以及开启时的
     * 调度器。Horizon 运行时由它处理队列，queue:work worker 保持
     * 关闭。
     *
     * @throws AgentException
     */
    public function apply(LaravelApp $app): void
    {
        $app->loadMissing('site.systemUser', 'workers', 'processes');
        $timeout = config('cpx.agent.job_timeout');
        // 被暂停的客户的应用不会运行任何内容；其设置会保留，
        // 解除暂停后恢复。
        $off = $app->site->isSuspended();
        $this->agent->call('laravel.queue.apply', $app->agentApp() + [
            'workers' => $off || $this->horizon($app) ? [] : $app->workers->map->agentSpec()->values()->all(),
        ], $timeout);
        $this->agent->call('laravel.schedule.apply', $app->agentApp() + ['enabled' => ! $off && $app->scheduler, 'skip' => array_values($app->skipped_tasks ?? [])], $timeout);
        $this->agent->call('laravel.process.apply', $app->agentApp() + [
            'processes' => $off ? [] : $app->processes->map->agentSpec()->values()->all(),
        ], $timeout);
    }

    /**
     * 为应用的代理、WebSocket 和维护页面重写站点的 Nginx 配置。
     *
     * @throws AgentException
     */
    public function applyWeb(LaravelApp $app): void
    {
        $app->loadMissing('site.systemUser', 'site.certificate');
        $site = $app->site;
        $site->setRelation('laravelApp', $app->load('processes'));
        $this->agent->call('site.apply', $site->agentSpec(), config('cpx.agent.job_timeout'));
    }

    /**
     * Horizon 是否处理该应用的队列。
     */
    public function horizon(LaravelApp $app): bool
    {
        return $app->processes->contains(fn ($p) => $p->kind === 'horizon' && $p->enabled);
    }
}
