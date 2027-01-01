<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 超级管理员专属域的兜底鉴权（如对话调试器）。
 *
 * 普通 admin 即使能进入管理工作台，也不能访问这些接口。
 */
class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum') ?? $request->user();

        if (! $user || ! $user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => '需要超级管理员权限',
            ], 403);
        }

        return $next($request);
    }
}
