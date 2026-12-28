<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 永不被封禁的地址或地址前缀：不会被手动封禁，也不会被 Fail2ban 或
 * Cpx AI 封禁。agent 将该列表保存在防火墙、Nginx 和 Fail2ban 的 jail
 * 中。
 */
#[Fillable(['address', 'country', 'note', 'user_id'])]
class IpAllow extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
