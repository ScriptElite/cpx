<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateApiKey;
use App\Models\ApiKey;
use App\Models\LaravelApiToken;
use App\Models\Setting;
use App\Services\Settings\ApiKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/me：bearer 身份是谁。命令行在登录后以及
 * 在 CI 中被提供密钥或令牌时调用。
 */
class MeController extends Controller
{
    public function show(Request $request, ApiKeys $keys): JsonResponse
    {
        $plain = (string) $request->bearerToken();
        $server = [
            'hostname' => Setting::get('panel.hostname') ?: (Setting::get('server.hostname') ?: gethostname()),
            'version' => config('cpx.version'),
        ];

        if (str_starts_with($plain, ApiKeys::PREFIX)) {
            $key = $keys->find($plain);
            if ($key === null || ! $key->isUsable()) {
                return AuthenticateApiKey::refuse(401, $key?->revoked_at ? __('This API key was revoked.') : ($key ? __('This API key has expired.') : __('Missing or invalid API key.')));
            }
            if (($refusal = AuthenticateApiKey::userRefusal($key, $user = $key->user)) !== null) {
                return AuthenticateApiKey::refuse(403, $refusal);
            }

            return response()->json(['data' => [
                'kind' => 'key',
                'name' => $user->name,
                'email' => $user->email,
                'account' => $user->is_admin ? 'admin' : ($user->isCustomer() ? 'customer' : 'member'),
                'role' => $user->adminRole(),
                'role_name' => $user->roleName(),
                'customer' => $user->isCustomer() ? $user->customer?->displayName() : null,
                'locale' => $user->preferredLocale(),
                'key' => [
                    // 命令行密钥的名称是按其批准者的语言写入的；
                    // 用读取者的语言显示更合适。
                    'name' => $key->kind === ApiKey::CLI && $key->client ? __('Command line: :client', ['client' => $key->client]) : $key->name,
                    'kind' => $key->kind,
                    'scope' => $user->isReadOnly() ? 'read' : $key->scope,
                    'expires_at' => $key->expires_at?->toIso8601String(),
                ],
                'app' => null,
                'server' => $server,
            ]]);
        }

        $token = LaravelApiToken::findPlain($plain);
        if ($token === null) {
            return AuthenticateApiKey::refuse(401, __('Missing or invalid API key.'));
        }

        return response()->json(['data' => [
            'kind' => 'token',
            'name' => $token->name,
            'email' => null,
            'account' => 'token',
            'role' => $token->ability,
            'role_name' => __(LaravelApiToken::ABILITIES[$token->ability][0] ?? $token->ability),
            'customer' => null,
            'locale' => null,
            'key' => null,
            'app' => $token->app->site->domain,
            'server' => $server,
        ]]);
    }

    /**
     * DELETE /api/v1/me：cpx logout。命令行密钥会被关闭（与在
     * Account security 中操作相同）；其他密钥和令牌保持不变，
     * 因为它们由面板管理。
     */
    public function destroy(Request $request, ApiKeys $keys): JsonResponse
    {
        $key = $keys->find((string) $request->bearerToken());
        if ($key === null || ! $key->isUsable()) {
            return AuthenticateApiKey::refuse(401, __('Missing or invalid API key.'));
        }
        if (! $key->isCli()) {
            return response()->json(['message' => __('This key is managed in the panel; close it on the API keys page.'), 'closed' => false]);
        }
        $keys->revoke($key);

        return response()->json(null, 204);
    }
}
