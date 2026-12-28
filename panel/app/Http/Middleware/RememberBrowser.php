<?php

namespace App\Http\Middleware;

use App\Services\Security\RememberedBrowsers;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * 会话结束后，让勾选过“记住我”的浏览器重新回到面板
 * （参见 RememberedBrowsers）。它先于登录校验运行，因此请求的页面
 * 会像会话仍在时一样直接打开。
 *
 * 此处不再读取 Laravel 自带的 remember cookie（以前有效期为 400 天）：
 * 它会被从请求中移除，并通知浏览器删除。
 */
class RememberBrowser
{
    public function __construct(private readonly RememberedBrowsers $browsers) {}

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        $old = $guard->getRecallerName();
        if ($request->cookies->has($old)) {
            $request->cookies->remove($old);
            Cookie::queue(Cookie::forget($old));
        }
        if ($request->hasSession() && $guard->guest()) {
            $this->browsers->signIn($request);
        }

        return $next($request);
    }
}
