<?php

namespace App\Services\Cloudflare;

use RuntimeException;

/**
 * 一次对 Cloudflare 的调用失败。消息为 Cloudflare 自身的表述，或说明
 * 无法连接 Cloudflare；code 为 Cloudflare 的错误码。
 */
class CloudflareException extends RuntimeException
{
    public function __construct(string $message, int $code = 0, public readonly int $status = 0)
    {
        parent::__construct($message, $code);
    }

    /**
     * 令牌缺少某项权限或已失效。
     */
    public function isAuthorization(): bool
    {
        return in_array($this->status, [401, 403], true) || in_array($this->getCode(), [9109, 10000, 10001], true);
    }
}
