<?php

namespace App\Http\Middleware;

use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API 以调用者通过 Accept-Language 请求的语言作答（cpx 命令行会发送
 * 自己的语言），否则使用英语，以便脚本在每个服务器上看到相同的消息。
 */
class ApiLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        Locales::apply(Locales::fromBrowser($request) ?? 'en');

        return $next($request);
    }
}
