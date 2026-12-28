<?php

use App\Http\Middleware\NoIndex;
use App\Http\Middleware\RememberBrowser;
use App\Http\Middleware\SetLocale;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // 部署 webhook 来自 Git 提供方和 CI，而不是表单。
        $middleware->validateCsrfTokens(except: ['hooks/*']);
        // 更新页面会跟踪更新所让面板进入的维护状态。
        $middleware->preventRequestsDuringMaintenance(except: ['settings/updates/progress/*']);
        // 勾选“记住我”的浏览器会在登录校验之前被放行（RememberBrowser），
        // 然后才切换为访问者的语言、服务器语言或浏览器语言（SetLocale）。
        $middleware->web(append: [RememberBrowser::class, SetLocale::class]);
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: RememberBrowser::class);
        // 面板的任何页面都不会被搜索引擎收录。放在最前面，
        // 以便更新时的维护页面也被标记。
        $middleware->prepend(NoIndex::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
