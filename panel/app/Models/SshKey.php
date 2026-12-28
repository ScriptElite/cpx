<?php

namespace App\Models;

use App\Models\Concerns\OwnedThroughAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 可以以站点 Linux 账户身份登录的 SSH 公钥。被放入回收站的密钥不再能
 * 登录，并等待其撤销期限结束。
 */
#[Fillable(['system_user_id', 'name', 'public_key', 'fingerprint'])]
class SshKey extends Model
{
    use OwnedThroughAccount, SoftDeletes;

    /**
     * @return BelongsTo<SystemUser, $this>
     */
    public function systemUser(): BelongsTo
    {
        return $this->belongsTo(SystemUser::class);
    }

    /**
     * 密钥算法的常见名称：“ED25519”、“RSA”。
     */
    public function typeLabel(): string
    {
        $type = strtok($this->public_key, ' ');

        return match (true) {
            str_contains($type, 'ed25519') => str_starts_with($type, 'sk-') ? 'ED25519-SK' : 'ED25519',
            str_contains($type, 'ecdsa') => str_starts_with($type, 'sk-') ? 'ECDSA-SK' : 'ECDSA',
            default => 'RSA',
        };
    }
}
