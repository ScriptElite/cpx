<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * 用于归属于某个 Linux 账户（system_user_id）的模型：客户只能看到自己
 * 账户的记录，管理员可以看到全部。
 */
trait OwnedThroughAccount
{
    /**
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->is_admin) {
            return;
        }
        if ($user->customer_id === null) {
            $query->whereRaw('false');

            return;
        }
        $query->whereHas('systemUser', fn ($u) => $u->where('customer_id', $user->customer_id));
    }
}
