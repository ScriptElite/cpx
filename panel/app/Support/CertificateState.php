<?php

namespace App\Support;

/**
 * 证书在列表和徽章中的呈现：将申请状态与已安装证书的剩余有效期结合起来。
 * 满足 <x-status-badge> 的接口。
 */
final class CertificateState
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

    public function needsAttention(): bool
    {
        return $this->tone === 'warn' || $this->tone === 'crit';
    }
}
