<?php

namespace App\Http\Middleware;

use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 为请求选择语言：优先使用已登录用户自己的选择，否则使用服务器
 * 默认值。登录前：使用登录页上选择的语言（?lang=），否则使用服务器
 * 默认值。不使用浏览器语言：新服务器在安装时选择语言之前显示英语。
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && Locales::supports($chosen = $request->query('lang'))) {
            $request->session()->put('locale', $chosen);
        }
        $user = $request->user();
        if ($user !== null) {
            $locale = Locales::forUser($user);
        } else {
            $session = $request->hasSession() ? $request->session()->get('locale') : null;
            $locale = Locales::supports($session) ? $session : Locales::serverDefault();
        }
        Locales::apply($locale);

        return $next($request);
    }
}
