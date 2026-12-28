<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * 用于归属于某个站点的模型：客户只能看到自己站点上的记录，管理员可以
 * 看到全部。
 */
trait OwnedThroughSite
{
    /**
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->is_admin) {
            $query->whereHas('site', fn ($s) => $s->visibleTo($user));
        }
    }
}
