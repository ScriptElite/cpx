<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 设置相关页面（面板设置、名称服务器、API 密钥、通知、日志和更新）
 * 以及 AI 设置仅限完整管理员访问。
 */
class EnsureFullAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isFullAdmin()) {
            return $next($request);
        }
        abort(403);
    }
}
