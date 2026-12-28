<?php

namespace App\Jobs;

use App\Models\SystemUser;
use App\Services\Files\FtpAccounts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 重新应用 Linux 账户的 SFTP 账户：被暂停客户的账户保留密码，
 * 但在客户恢复之前无法登录。
 */
class SyncFtpAccounts implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public int $systemUserId) {}

    public function handle(FtpAccounts $accounts): void
    {
        $account = SystemUser::find($this->systemUserId);
        if ($account !== null) {
            $accounts->applyAccount($account);
        }
    }
}
