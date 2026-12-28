<?php

namespace App\Enums;

enum SiteStatus: string
{
    case Provisioning = 'provisioning';
    case Active = 'active';
    case Failed = 'failed';
    case Deleting = 'deleting';
    case Renaming = 'renaming';

    public function label(): string
    {
        return match ($this) {
            self::Provisioning => __('Preparing'),
            self::Active => __('Online'),
            self::Failed => __('Error'),
            self::Deleting => __('Deleting'),
            self::Renaming => __('Changing domain'),
        };
    }

    /**
     * 状态颜色的设计令牌：ok、warn、crit 或 info。
     */
    public function tone(): string
    {
        return match ($this) {
            self::Provisioning, self::Deleting, self::Renaming => 'info',
            self::Active => 'ok',
            self::Failed => 'crit',
        };
    }

    /**
     * 当代理仍在处理该站点时为 true。
     */
    public function isBusy(): bool
    {
        return $this === self::Provisioning || $this === self::Deleting || $this === self::Renaming;
    }
}
