<?php

namespace App\Jobs;

use App\Models\SystemUser;
use App\Services\Databases\Databases;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 重新应用账户的数据库用户：被暂停客户的用户保留密码，
 * 但在客户恢复之前不得使用任何数据库。
 */
class SyncDatabaseUsers implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public int $systemUserId) {}

    public function handle(Databases $databases): void
    {
        $account = SystemUser::find($this->systemUserId);
        if ($account !== null) {
            $databases->applyAccount($account);
        }
    }
}
