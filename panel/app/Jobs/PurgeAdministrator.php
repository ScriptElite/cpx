<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Settings\Administrators;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 在“撤销”过期后删除已移除管理员的账户。
 * 其操作仍会以他们的名义保留在 Activity log 中。
 */
class PurgeAdministrator implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $userId) {}

    public function handle(): void
    {
        $user = User::where('is_admin', true)->whereNotNull('removed_at')->find($this->userId);
        if ($user !== null && $user->removed_at->lte(now()->subMinutes(Administrators::UNDO_MINUTES)->addSeconds(30))) {
            $user->delete();
        }
    }
}
