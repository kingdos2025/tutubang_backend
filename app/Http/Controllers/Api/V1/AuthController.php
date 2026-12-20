<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\UserResource;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\WalletAccount;
use App\Services\TaskProgressService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends ApiController
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:191',
            'email' => 'required|email|max:191|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            'invite_code' => 'nullable|string|max:32|exists:users,invite_code',
            'tenant_id' => 'nullable|integer|exists:tenants,id',
        ]);

        $inviter = isset($data['invite_code'])
            ? User::where('invite_code', $data['invite_code'])->first()
            : null;

        // 未指定租户时：优先继承邀请人租户，否则落到默认平台租户，
        // 保证新用户登录后能看到平台内容（否则 tenant_id=null 只能看到平台全局角色）。
        $tenantId = $data['tenant_id']
            ?? $inviter?->tenant_id
            ?? Tenant::query()->where('slug', 'default')->value('id')
            ?? Tenant::query()->where('status', 'active')->orderBy('id')->value('id');

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'tenant_id' => $tenantId,
            'invited_by' => $inviter?->id,
            'invite_code' => 'u'.Str::lower(Str::random(9)),
            'level' => 1,
            'level_name' => '初入朱门',
        ]);

        UserProfile::firstOrCreate(['user_id' => $user->id], [
            'display_name' => $user->name,
        ]);
        WalletAccount::firstOrCreate(['user_id' => $user->id]);
        if ($inviter) {
            app(TaskProgressService::class)->bump($inviter, 'invite', 1);
        }

        Auth::login($user);
        $token = $user->createToken('xiangcaoai-'.Str::limit($request->userAgent() ?? 'web', 40), $this->abilitiesFor($user));

        return $this->success([
            'user' => new UserResource($user->load(['profile', 'wallet'])),
            'token' => $token->plainTextToken,
        ], '注册成功', 201);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $credentials['email'])->first();
        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return $this->fail('邮箱或密码错误', 422);
        }
        if ($user->status !== 'active') {
            return $this->fail('账号已被禁用', 403);
        }

        Auth::login($user);
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        app(WalletService::class)->expireCoinsForUser($user);
        $token = $user->createToken('xiangcaoai-'.Str::limit($request->userAgent() ?? 'web', 40), $this->abilitiesFor($user));

        return $this->success([
            'user' => new UserResource($user->load(['profile', 'wallet'])),
            'token' => $token->plainTextToken,
        ], '登录成功');
    }

    public function logout(Request $request): JsonResponse
    {
        // 纯 Bearer（personal access token）时删除该 token；
        // Sanctum 的 cookie/guard 会话返回的是 TransientToken，没有 delete()，需跳过。
        $accessToken = $request->user('sanctum')?->currentAccessToken();
        if ($accessToken instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $accessToken->delete();
        }
        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $this->success(null, '已退出登录');
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        if (! $user) {
            return $this->fail('未登录', 401);
        }

        app(WalletService::class)->expireCoinsForUser($user);
        $user->unsetRelation('wallet');

        return $this->success(new UserResource($user->loadMissing(['profile', 'wallet', 'tenant'])));
    }

    public function tenants(): JsonResponse
    {
        $user = $this->user();
        $query = Tenant::where('status', 'active');
        if (! $user?->isSuperAdmin()) {
            $query->where('id', $user?->tenant_id ?? 0);
        }

        return $this->success($query->get(['id', 'name', 'slug', 'domain']));
    }

    protected function abilitiesFor(User $user): array
    {
        return match ($user->role) {
            'super_admin' => ['*'],
            'admin' => ['admin:*', 'chat:use', 'content:manage'],
            'creator' => ['chat:use', 'content:create'],
            default => ['chat:use'],
        };
    }
}
