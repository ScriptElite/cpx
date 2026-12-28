<?php

namespace App\Services\Settings;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * 设置 → API 密钥：面板 API（/api/v1）使用的密钥，供计费系统、脚本和监控使用。
 *
 * 完整密钥只显示一次，仅保存其 SHA-256。密钥以创建它的完整管理员身份行事，
 * 并在该人被移除或不再是完整管理员时失效。
 */
class ApiKeys
{
    public const PREFIX = 'sfx_panel_';

    /** 每个密钥每分钟的请求数。 */
    public const PER_MINUTE = 60;

    /** 已撤销的密钥可被恢复的时间。 */
    public const UNDO_MINUTES = 10;

    /**
     * @param  list<string>  $ips  地址或 CIDR 网段；为空表示不限
     * @return array{0: ApiKey, 1: string} 密钥及其明文
     */
    public function create(User $by, string $name, string $scope, array $ips, ?\DateTimeInterface $expires, string $kind = ApiKey::PANEL, ?string $client = null): array
    {
        $plain = self::PREFIX.Str::random(40);
        $key = ApiKey::create([
            'user_id' => $by->id,
            'kind' => $kind,
            'client' => $client,
            'name' => $name,
            'prefix' => substr($plain, 0, strlen(self::PREFIX) + 4),
            'token_hash' => hash('sha256', $plain),
            'scope' => $scope,
            'allowed_ips' => $ips === [] ? null : array_values($ips),
            'expires_at' => $expires,
        ]);

        return [$key, $plain];
    }

    /**
     * 与明文密钥匹配的密钥，无论是否可用。
     */
    public function find(string $plain): ?ApiKey
    {
        if (! str_starts_with($plain, self::PREFIX) || strlen($plain) > 100) {
            return null;
        }

        return ApiKey::with('user')->where('token_hash', hash('sha256', $plain))->first();
    }

    public function revoke(ApiKey $key): void
    {
        $key->update(['revoked_at' => now()]);
    }

    public function restore(ApiKey $key): bool
    {
        if ($key->revoked_at === null || $key->revoked_at->lt(now()->subMinutes(self::UNDO_MINUTES))) {
            return false;
        }
        $key->update(['revoked_at' => null]);

        return true;
    }
}
