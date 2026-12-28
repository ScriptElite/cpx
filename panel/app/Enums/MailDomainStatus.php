<?php

namespace App\Enums;

enum MailDomainStatus: string
{
    case Syncing = 'syncing';
    case Active = 'active';
    case Failed = 'failed';
    case Deleting = 'deleting';

    public function label(): string
    {
        return match ($this) {
            self::Syncing => __('Applying'),
            self::Active => __('Mail on'),
            self::Failed => __('Error'),
            self::Deleting => __('Turning off'),
        };
    }

    /**
     * 状态颜色的设计令牌：ok、warn、crit 或 info。
     */
    public function tone(): string
    {
        return match ($this) {
            self::Syncing, self::Deleting => 'info',
            self::Active => 'ok',
            self::Failed => 'crit',
        };
    }

    /**
     * 当代理仍在处理该域名时为 true。
     */
    public function isBusy(): bool
    {
        return $this === self::Syncing || $this === self::Deleting;
    }
}
