<?php

namespace App\Enums;

enum GitDeploymentStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    // 文件已上线，但部署后执行的命令失败了。
    case CommandsFailed = 'commands_failed';

    public function label(): string
    {
        return match ($this) {
            self::Queued => __('Queued'),
            self::Running => __('Running'),
            self::Succeeded => __('Succeeded'),
            self::Failed => __('Failed'),
            self::CommandsFailed => __('Live, command failed'),
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Queued, self::Running => 'info',
            self::Succeeded => 'ok',
            self::Failed => 'crit',
            self::CommandsFailed => 'warn',
        };
    }

    public function isBusy(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }

    /**
     * 当部署的文件已上线时为 true。
     */
    public function isLive(): bool
    {
        return $this === self::Succeeded || $this === self::CommandsFailed;
    }
}
