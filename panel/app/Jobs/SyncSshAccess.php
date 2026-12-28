<?php

namespace App\Jobs;

use App\Models\SystemUser;
use App\Services\Files\SshAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 重新应用 Linux 账户的 SSH 访问：被暂停客户保留密钥和密码，
 * 但在客户恢复之前无法登录。
 */
class SyncSshAccess implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public int $systemUserId) {}

    public function handle(SshAccess $ssh): void
    {
        $account = SystemUser::find($this->systemUserId);
        if ($account !== null && $account->ssh_access !== SshAccess::OFF) {
            $ssh->apply($account);
        }
    }
}
