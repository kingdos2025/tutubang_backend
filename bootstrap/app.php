<?php

use App\Http\Middleware\EnsureUserActive;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureSuperAdmin;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->validateCsrfTokens(except: ['broadcasting/auth']);

        // 本项目是纯 API，没有名为 login 的命名路由。
        // Laravel 默认会给 Authenticate 中间件注册 fn () => route('login')，
        // 未登录且请求未带 Accept: application/json 时会抛 RouteNotFoundException（HTTP 500）。
        // 传 null 表示「不重定向」，交由异常处理器统一返回 401 JSON。
        $middleware->redirectGuestsTo(null);

        $middleware->alias([
            'active' => EnsureUserActive::class,
            'admin' => EnsureAdmin::class,
            'super_admin' => EnsureSuperAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('broadcasting/*'),
        );
    })->create();
