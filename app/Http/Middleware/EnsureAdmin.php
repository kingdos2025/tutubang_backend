<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 管理员域的兜底鉴权：所有 /api/v1/admin/* 路由都必须在控制器之外再校验一次角色。
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum') ?? $request->user();

        if (! $user || ! $user->isAdmin()) {
            return response()->json([
                'success' => false,
                'message' => '需要管理员权限',
            ], 403);
        }

        return $next($request);
    }
}
