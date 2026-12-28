<?php

namespace App\Services\Git;

use RuntimeException;

/**
 * 一次失败的 GitHub、GitLab 或 Bitbucket 请求。当账户的登录已失效、
 * 需要重新连接时 $expired 为 true；$status 为 HTTP 状态码
 * （无法连接主机时为 0）。
 */
class GitProviderException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly bool $expired = false)
    {
        parent::__construct($message);
    }
}
