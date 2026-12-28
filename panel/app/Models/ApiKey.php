<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * 面板 API 的密钥。完整密钥只显示一次，仅保留其 SHA-256。密钥在其
 * 作用域内以其所属人员的身份行事：read（仅 GET）或 write。
 *
 * 共两种：panel 密钥，由完整管理员在 API keys 下创建，供计费系统
 * 和脚本使用；以及 CLI 密钥，在某人对 cpx 命令行登录并在浏览器中
 * 批准时创建。cli 密钥可以做其所属人员在面板中能做的任何事。
 */
#[Fillable(['user_id', 'kind', 'client', 'name', 'prefix', 'token_hash', 'scope', 'allowed_ips', 'last_used_at', 'last_used_ip', 'expires_at', 'revoked_at'])]
#[Hidden(['token_hash'])]
class ApiKey extends Model
{
    /** 作用域：键 => [名称, 该密钥可执行的操作]。 */
    public const SCOPES = [
        'read' => ['Read-only', 'Reads only: sites, customers, plans, DNS and server status.'],
        'write' => ['Read and write', 'Reads, and also creates, changes and deletes sites, customers and DNS records.'],
    ];

    public const PANEL = 'panel';

    public const CLI = 'cli';

    protected $attributes = [
        'kind' => self::PANEL,
    ];

    protected function casts(): array
    {
        return [
            'allowed_ips' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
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
     * @param  Builder<ApiKey>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->whereNull('revoked_at')->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function isCli(): bool
    {
        return $this->kind === self::CLI;
    }

    public function scopeName(): string
    {
        return self::SCOPES[$this->scope][0] ?? $this->scope;
    }

    /**
     * $ip 是否可以使用该密钥：除非密钥列出了一组地址，否则允许任意地址。
     */
    public function allowsIp(?string $ip): bool
    {
        if ($this->allowed_ips === null || $this->allowed_ips === []) {
            return true;
        }

        return $ip !== null && IpUtils::checkIp($ip, $this->allowed_ips);
    }
}
