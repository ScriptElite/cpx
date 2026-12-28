<?php

namespace App\Http\Middleware;

use App\Exceptions\ReadOnlyAccount;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 只读管理员的普通表单提交（上传、保存文件、以客户身份登录）会被
 * 拒绝。Livewire 自身的路由可以通过：其调用会逐个检查
 * （ReadOnlyGuard）。仅凭 X-Livewire 请求头不足以放行，任何人都能
 * 发送它。
 */
class RefuseReadOnlyChanges
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || $request->routeIs('livewire.*') || $request->routeIs('logout', 'impersonation.leave')
            || ! $request->user()?->isReadOnly()) {
            return $next($request);
        }
        throw new ReadOnlyAccount;
    }
}
