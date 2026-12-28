<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 等待其所属人员确认的命令行登录：`cpx login` 显示一个代码和一个
 * 链接，人员在浏览器中批准，命令行随后一次性获取其新密钥。
 */
#[Fillable(['code', 'device_hash', 'client', 'ip', 'status', 'user_id', 'api_key_id', 'secret', 'expires_at'])]
#[Hidden(['device_hash', 'secret'])]
class CliLogin extends Model
{
    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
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

    /**
     * @return BelongsTo<ApiKey, $this>
     */
    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isPending(): bool
    {
        return $this->status === 'pending' && ! $this->isExpired();
    }
}
