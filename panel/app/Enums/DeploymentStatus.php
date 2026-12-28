<?php

namespace App\Enums;

enum DeploymentStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    // 健康检查失败，上一个版本已重新上线。
    case RolledBack = 'rolled_back';
    // 健康检查失败，新版本仍保持在线。
    case Unhealthy = 'unhealthy';

    public function label(): string
    {
        return match ($this) {
            self::Queued => __('Queued'),
            self::Running => __('Running'),
            self::Succeeded => __('Succeeded'),
            self::Failed => __('Failed'),
            self::RolledBack => __('Health check failed, rolled back'),
            self::Unhealthy => __('Live, health check failed'),
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Queued, self::Running => 'info',
            self::Succeeded => 'ok',
            self::Failed, self::RolledBack => 'crit',
            self::Unhealthy => 'warn',
        };
    }

    public function isBusy(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }

    /**
     * 当部署的版本上线并保持在线时为 true。
     */
    public function isLive(): bool
    {
        return $this === self::Succeeded || $this === self::Unhealthy;
    }
}
