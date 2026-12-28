<?php

namespace App\Http\Middleware;

use App\Models\Package;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 客户的密钥只有在套餐包含对应特性时才能访问 DNS、邮件和备份，
 * 与面板中一致。
 */
class EnsureApiFeature
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (! $request->user()->allows($feature)) {
            return AuthenticateApiKey::refuse(403, __('Your plan does not include :feature.', ['feature' => __(Package::FEATURES[$feature][1] ?? $feature)]));
        }

        return $next($request);
    }
}
