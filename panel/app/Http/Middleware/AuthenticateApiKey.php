<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\Settings\ApiKeys;
use App\Support\Impersonation;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * 面板 API 以 bearer token 形式接收 API 密钥。随后请求以密钥所属
 * 用户的身份执行，并受该用户在面板中权限的限制：
 *
 * - 面板密钥（API keys）仅在其创建者是完整管理员时可用；
 * - 命令行密钥按其用户身份：管理员可做其角色允许的一切（只读管理员
 *   只能读取），客户仅能操作其套餐内的自有托管资源，Laravel 团队成员
 *   仅能操作其应用。
 *
 * 只读密钥只能 GET。$who 是路由的适用对象："admin" 仅管理员，
 * "account" 为管理员和客户，"any" 为所有已登录用户。
 */
class AuthenticateApiKey
{
    public function __construct(private readonly ApiKeys $keys) {}

    public function handle(Request $request, Closure $next, string $who = 'account'): Response
    {
        $key = $this->keys->find((string) $request->bearerToken());
        if ($key === null || ! $key->isUsable()) {
            return self::refuse(401, $key?->revoked_at ? __('This API key was revoked.') : ($key ? __('This API key has expired.') : __('Missing or invalid API key.')));
        }
        if (! $key->allowsIp($request->ip())) {
            return self::refuse(403, __('This API key may not be used from :ip.', ['ip' => $request->ip()]));
        }
        $user = $key->user;
        if (($refusal = self::userRefusal($key, $user)) !== null) {
            return self::refuse(403, $refusal);
        }
        if (! $request->isMethodSafe() && ($key->scope !== 'write' || $user->isReadOnly())) {
            return self::refuse(403, $user->isReadOnly() ? __('Read-only administrators cannot change anything.') : __('This API key is read-only.'));
        }
        if ($who === 'admin' && ! $user->is_admin) {
            return self::refuse(403, __('Only administrators can do this.'));
        }
        if ($who === 'account' && ! $user->is_admin && ! $user->isCustomer()) {
            return self::refuse(403, __('Your account can only work on the Laravel applications you were added to.'));
        }
        if (($limited = self::limit('cpx-api:'.$key->id)) !== null) {
            return $limited;
        }

        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute()) || $key->last_used_ip !== $request->ip()) {
            $key->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }
        Auth::setUser($user);
        $request->attributes->set('api_key', $key);

        return $next($request);
    }

    /**
     * 说明为何 $user 不能再使用 $key，否则返回 null。
     */
    public static function userRefusal(ApiKey $key, ?User $user): ?string
    {
        if ($user === null || $user->removed_at !== null) {
            return __('The owner of this API key can no longer use the panel.');
        }
        if (! $key->isCli() && ! $user->isFullAdmin()) {
            return __('The administrator who made this API key can no longer use the API.');
        }
        if ($user->customer_id !== null && ! $user->is_admin && ($user->customer === null || $user->customer->isSuspended())) {
            return __(Impersonation::SUSPENDED);
        }

        return null;
    }

    /**
     * 为 $limit 记录一次请求；额度用尽后返回拒绝响应。
     */
    public static function limit(string $limit): ?JsonResponse
    {
        if (RateLimiter::tooManyAttempts($limit, ApiKeys::PER_MINUTE)) {
            $seconds = RateLimiter::availableIn($limit);

            return self::refuse(429, __('Too many requests; try again in :seconds seconds.', ['seconds' => $seconds]))
                ->header('Retry-After', (string) $seconds);
        }
        RateLimiter::hit($limit, 60);

        return null;
    }

    public static function refuse(int $status, string $message): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }

    public static function key(Request $request): ApiKey
    {
        return $request->attributes->get('api_key');
    }
}
