<?php

namespace App\Http\Middleware;

use App\Models\LaravelApiToken;
use App\Models\LaravelApp;
use App\Services\Settings\ApiKeys;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel 应用 API（/api/v1/apps/{domain}）接受两种凭据：应用自身的
 * 令牌（Access & API），仅对该应用有效且受其权限范围限制；或用户的
 * API 密钥，按该用户在此应用上的角色生效。
 *
 * $ability 是路由所需的能力：view、deploy、operate 或 manage
 * （对用户而言 deploy 等同 operate）。$feature 若提供，则是客户应用
 * 所需的套餐特性（例如命令所需的 shell）。
 */
class AuthenticateAppAccess
{
    public function __construct(private readonly ApiKeys $keys) {}

    public function handle(Request $request, Closure $next, string $ability = 'view', ?string $feature = null): Response
    {
        $plain = (string) $request->bearerToken();
        $domain = mb_strtolower((string) $request->route('domain'));

        if (str_starts_with($plain, ApiKeys::PREFIX)) {
            $key = $this->keys->find($plain);
            if ($key === null || ! $key->isUsable()) {
                return AuthenticateApiKey::refuse(401, $key?->revoked_at ? __('This API key was revoked.') : ($key ? __('This API key has expired.') : __('Missing or invalid API key.')));
            }
            if (! $key->allowsIp($request->ip())) {
                return AuthenticateApiKey::refuse(403, __('This API key may not be used from :ip.', ['ip' => $request->ip()]));
            }
            $user = $key->user;
            if (($refusal = AuthenticateApiKey::userRefusal($key, $user)) !== null) {
                return AuthenticateApiKey::refuse(403, $refusal);
            }
            if (! $request->isMethodSafe() && ($key->scope !== 'write' || $user->isReadOnly())) {
                return AuthenticateApiKey::refuse(403, $user->isReadOnly() ? __('Read-only administrators cannot change anything.') : __('This API key is read-only.'));
            }
            $app = $this->find($domain);
            if ($app === null || $user->laravelRole($app) === null) {
                return AuthenticateApiKey::refuse(404, __('There is no Laravel application :domain.', ['domain' => $domain]));
            }
            if (! $user->canOnApp($app, $ability === 'deploy' ? 'operate' : $ability)) {
                return AuthenticateApiKey::refuse(403, __('Your role on this application does not allow this.'));
            }
            if ($feature !== null && ! $user->mayUseOnApp($app, $feature)) {
                return AuthenticateApiKey::refuse(403, __('The plan does not include this feature.'));
            }
            if (($limited = AuthenticateApiKey::limit('cpx-api:'.$key->id)) !== null) {
                return $limited;
            }
            if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute()) || $key->last_used_ip !== $request->ip()) {
                $key->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
            }
            Auth::setUser($user);
            $request->attributes->set('api_key', $key);
            $request->attributes->set('actor', $user->name);
        } else {
            $token = LaravelApiToken::findPlain($plain);
            if ($token === null) {
                return AuthenticateApiKey::refuse(401, __('Missing or invalid API token.'));
            }
            if ($token->app->site->domain !== $domain) {
                return AuthenticateApiKey::refuse(403, __('This token belongs to another application.'));
            }
            if (! $token->can($ability)) {
                return AuthenticateApiKey::refuse(403, __('This token is for deploying only; create a token with Developer rights under Access and API.'));
            }
            $app = $token->app;
            if ($feature !== null && ! $this->appHas($app, $feature)) {
                return AuthenticateApiKey::refuse(403, __('The plan does not include this feature.'));
            }
            if (($limited = AuthenticateApiKey::limit('cpx-app-token:'.$token->id)) !== null) {
                return $limited;
            }
            $token->forceFill([
                'last_used_at' => now(),
                'last_used_ip' => $request->ip(),
                'last_used_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            ])->save();
            $request->attributes->set('api_token', $token);
            $request->attributes->set('actor', 'API: '.$token->name);
        }
        $request->attributes->set('laravel_app', $app);

        return $next($request);
    }

    private function find(string $domain): ?LaravelApp
    {
        return LaravelApp::with('site.systemUser')->whereHas('site', fn ($q) => $q->where('domain', $domain))->first();
    }

    /**
     * 拥有 $app 的客户其套餐是否包含 $feature（
     * 无所有者的应用拥有全部特性）。
     */
    private function appHas(LaravelApp $app, string $feature): bool
    {
        $app->loadMissing('site.systemUser.customer.package');
        $package = $app->site?->customer()?->package;

        return $package === null || $package->allows($feature);
    }
}
