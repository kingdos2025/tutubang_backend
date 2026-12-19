<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        if ($user && $user->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => '账号已被禁用',
            ], 403);
        }

        return $next($request);
    }
}
