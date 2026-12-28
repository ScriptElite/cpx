<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 面板用户通过 OAuth 连接的 GitHub、GitLab 或 Bitbucket 账户。其令牌
 * 用于列出用户的仓库，并向其选择的仓库添加 Cpx 的部署密钥和 webhook；
 * 代码从不用它来拉取。每个用户连接自己的账户。
 */
#[Fillable(['user_id', 'provider', 'remote_id', 'username', 'access_token', 'refresh_token', 'expires_at'])]
class GitAccount extends Model
{
    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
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
     * @return HasMany<GitRepository, $this>
     */
    public function gitRepositories(): HasMany
    {
        return $this->hasMany(GitRepository::class);
    }

    /**
     * @return HasMany<LaravelApp, $this>
     */
    public function laravelApps(): HasMany
    {
        return $this->hasMany(LaravelApp::class);
    }

    /**
     * 当令牌即将到期、需要先刷新时为 true（GitLab 和 Bitbucket 的令牌
     * 有效期为两小时）。
     */
    public function expiresSoon(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lt(now()->addMinute());
    }
}
