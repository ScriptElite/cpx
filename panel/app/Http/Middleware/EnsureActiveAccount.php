<?php

namespace App\Http\Middleware;

use App\Support\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 登出账户被暂停或删除的客户，以及已被移除的管理员。以被暂停客户
 * 身份查看面板的管理员不受影响。
 */
class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user?->removed_at !== null) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => __('Your account was removed.')]);
        }
        if ($user !== null && $user->customer_id !== null && ! Impersonation::active()) {
            $customer = $user->customer;
            if ($customer === null || $customer->isSuspended()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->withErrors(['email' => __(Impersonation::SUSPENDED)]);
            }
        }

        return $next($request);
    }
}
