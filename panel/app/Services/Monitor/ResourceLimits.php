<?php

namespace App\Services\Monitor;

use App\Models\ResourceLimit;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * 对站点 CPU、内存和 PHP 工作进程的临时上限，由 agent 执行并按时结束。
 *
 * 这是 AI 无需询问即可执行的两种操作之一，因此所有调用都必须经过这里；
 * AI（source 为 "ai"）最多只能设置两小时的上限。
 */
class ResourceLimits
{
    /** AI 可自行设置的最长时限。 */
    public const AI_MAX_MINUTES = 120;

    /** 任何人可设置的最长时限：一周。 */
    public const MAX_MINUTES = 7 * 24 * 60;

    /** 面板中提供的时长选项，单位为分钟。 */
    public const DURATIONS = [15 => '15 min', 30 => '30 min', 60 => '1 hour', 360 => '6 hours', 1440 => '24 hours'];

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 为站点设置上限，替换其现有上限。
     *
     * @param  int|null  $cpu  单个 CPU 核心的百分比（100 = 一个核心）
     *
     * @throws MonitorException 无法按请求设置上限时
     * @throws AgentException
     */
    public function apply(Site $site, ?int $cpu, ?int $memoryMb, ?int $phpWorkers, int $minutes, string $reason = '',
        ?User $by = null, string $source = 'panel'): ResourceLimit
    {
        $cpu = $cpu ?: null;
        $memoryMb = $memoryMb ?: null;
        $phpWorkers = $phpWorkers ?: null;
        if ($cpu === null && $memoryMb === null && $phpWorkers === null) {
            throw new MonitorException(__('Limit at least one of CPU, memory or PHP workers.'));
        }
        if ($cpu !== null && ($cpu < 5 || $cpu > 6400)) {
            throw new MonitorException(__('The CPU limit must be between 5% and 6400% of one core.'));
        }
        if ($memoryMb !== null && $memoryMb < 64) {
            throw new MonitorException(__('The memory limit must be at least 64 MB.'));
        }
        if ($phpWorkers !== null && ($phpWorkers < 1 || $phpWorkers > 1000)) {
            throw new MonitorException(__('The PHP worker count must be between 1 and 1000.'));
        }
        if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
            throw new MonitorException(__('The duration must be between 1 minute and 7 days.'));
        }
        if ($source === 'ai' && $minutes > self::AI_MAX_MINUTES) {
            throw new MonitorException(__('AI can limit a site for 2 hours at most.'));
        }

        $this->agent->call('monitor.limit.apply', [
            'domain' => $site->domain,
            'cpu' => $cpu ?? 0,
            'memory_mb' => $memoryMb ?? 0,
            'php_workers' => $phpWorkers ?? 0,
            'seconds' => $minutes * 60,
        ], config('cpx.agent.job_timeout'));

        $site->resourceLimits()->active()->update(['removed_at' => now()]);

        return $site->resourceLimits()->create([
            'cpu' => $cpu,
            'memory_mb' => $memoryMb,
            'php_workers' => $phpWorkers,
            'reason' => $reason !== '' ? mb_substr($reason, 0, 200) : null,
            'source' => $source,
            'user_id' => $by?->id,
            'expires_at' => now()->addMinutes($minutes),
        ]);
    }

    /**
     * 立即结束某个上限。
     *
     * @throws AgentException
     */
    public function lift(ResourceLimit $limit): void
    {
        if ($limit->isActive()) {
            $this->agent->call('monitor.limit.remove', ['domain' => $limit->site->domain], config('cpx.agent.job_timeout'));
        }
        $limit->update(['removed_at' => $limit->removed_at ?? now()]);
    }

    /**
     * 停止站点的 PHP-FPM 工作进程，使工作进程挂起的进程池在下次请求时
     * 重新开始。不会影响其他站点。返回被停止的工作进程数。
     *
     * @throws AgentException
     */
    public function restartPhp(Site $site): int
    {
        $result = $this->agent->call('php.restart', ['domain' => $site->domain], config('cpx.agent.job_timeout'));

        return (int) ($result['stopped'] ?? 0);
    }
}
