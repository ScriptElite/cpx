<?php

namespace App\Enums;

enum WordPressOperationStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    // 更新破坏了站点，已自动回滚。
    case RolledBack = 'rolled_back';
    // 更新已完成，但其中某项（某个插件）失败了。
    case Partial = 'partial';

    public function label(): string
    {
        return match ($this) {
            self::Queued => __('Queued'),
            self::Running => __('Running'),
            self::Succeeded => __('Succeeded'),
            self::Failed => __('Failed'),
            self::RolledBack => __('Restored'),
            self::Partial => __('Partly succeeded'),
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Queued, self::Running => 'info',
            self::Succeeded => 'ok',
            self::Failed => 'crit',
            self::RolledBack, self::Partial => 'warn',
        };
    }

    public function isBusy(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }
}
