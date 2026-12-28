<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 登录时勾选“记住我”的浏览器：在 expires_at 之前，它的会话结束后
 * 无需再输入密码即可回到面板（参见 RememberedBrowsers）。
 */
#[Fillable(['user_id', 'token_hash', 'password_hash', 'ip_address', 'user_agent', 'last_used_at', 'expires_at'])]
#[Hidden(['token_hash', 'password_hash'])]
class RememberedBrowser extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
