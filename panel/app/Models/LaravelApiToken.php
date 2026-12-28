<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * 一个 Laravel 应用的部署令牌，用于 CI 和命令行。仅存储其 SHA-256；
 * 令牌只显示一次。
 *
 * 其可执行的操作（ability）：deploy，部署、跟踪部署并打开预览；或
 * operate，额外包含 .env、命令、队列、维护模式和日志。
 */
#[Fillable(['laravel_app_id', 'name', 'ability', 'token_hash', 'last_four', 'created_by', 'last_used_at', 'last_used_ip', 'last_used_agent', 'revoked_at'])]
class LaravelApiToken extends Model
{
    public const PREFIX = 'sfx_';

    /** 能力：键 => [名称, 该令牌可执行的操作]。 */
    public const ABILITIES = [
        'deploy' => ['Deployment', 'Deploys, follows deploys, opens and removes previews.'],
        'operate' => ['Developer', 'Deploys, and also .env, commands, queues, maintenance mode and logs.'],
    ];

    protected $attributes = [
        'ability' => 'deploy',
    ];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LaravelApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(LaravelApp::class, 'laravel_app_id');
    }

    /**
     * 创建一个令牌；返回模型和明文令牌。
     *
     * @return array{0: LaravelApiToken, 1: string}
     */
    public static function issue(LaravelApp $app, string $name, ?User $by = null, string $ability = 'deploy'): array
    {
        $plain = self::PREFIX.Str::random(40);
        $token = $app->apiTokens()->create([
            'name' => $name,
            'ability' => $ability,
            'token_hash' => hash('sha256', $plain),
            'last_four' => substr($plain, -4),
            'created_by' => $by?->name,
        ]);

        return [$token, $plain];
    }

    /**
     * 该令牌是否可在其应用上执行 $ability（view、deploy 或 operate）。
     * 令牌的任何操作都不会触及 manage。
     */
    public function can(string $ability): bool
    {
        return match ($ability) {
            'view', 'deploy' => true,
            'operate' => $this->ability === 'operate',
            default => false,
        };
    }

    /**
     * 与明文令牌匹配的有效令牌（若有）。
     */
    public static function findPlain(string $plain): ?self
    {
        if (! str_starts_with($plain, self::PREFIX) || strlen($plain) > 100) {
            return null;
        }

        return static::with('app.site')->where('token_hash', hash('sha256', $plain))->whereNull('revoked_at')->first();
    }
}
