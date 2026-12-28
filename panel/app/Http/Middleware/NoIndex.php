<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 搜索引擎永远不收录面板、其登录页或其提供的任何内容，也不保留其
 * 快照或摘要。cpx-web 会发送同样的响应头；当面板通过其他方式被访问
 * 时，由本中间件保证效果。
 */
class NoIndex
{
    public const VALUE = 'noindex, nofollow, noarchive, nosnippet';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Robots-Tag', self::VALUE);

        return $response;
    }
}
