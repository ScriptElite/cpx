<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 托管相关页面（站点、DNS、邮件、SSL）面向管理员和客户，客户只能
 * 看到自己的资源。Laravel 团队成员会被引导至其应用。
 */
class EnsureHostingAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user?->is_admin || $user?->isCustomer()) {
            return $next($request);
        }
        if ($request->isMethod('GET') && $request->routeIs('dashboard')) {
            return redirect()->route('laravel.index');
        }
        abort(403);
    }
}
