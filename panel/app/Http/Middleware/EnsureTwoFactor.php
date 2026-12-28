<?php

namespace App\Http\Middleware;

use App\Services\Security\TwoFactor;
use App\Support\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 对必须使用两步登录的账户（安全 → 登录），在完成设置前将其引导到
 * 安全页面。以客户身份查看面板的管理员不受拦截。
 */
class EnsureTwoFactor
{
    public function __construct(private readonly TwoFactor $twoFactor) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user !== null && ! Impersonation::active() && ! $request->routeIs('account.security', 'logout', 'impersonation.leave')
            && $this->twoFactor->mustSetUp($user)) {
            return redirect()->route('account.security')->with('two_factor_required', true);
        }

        return $next($request);
    }
}
