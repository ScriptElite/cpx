<?php

namespace App\Support;

/**
 * 供 <x-status-badge> 使用的带状态颜色的标签，适用于并非枚举组成的状态。
 */
final class Badge
{
    public function __construct(
        private readonly string $label,
        private readonly string $tone,
        private readonly bool $busy = false,
    ) {}

    public function label(): string
    {
        return $this->label;
    }

    /**
     * 状态颜色对应的设计令牌：ok、warn、crit、info 或 muted。
     */
    public function tone(): string
    {
        return $this->tone;
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }
}
