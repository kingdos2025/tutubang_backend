<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\RegistrationVerificationException;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\WalletAccount;
use App\Services\RegistrationVerificationService;
use App\Services\TaskProgressService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends ApiController
{
    /**
     * 发送邮箱注册验证码（无需登录）。
     */
    public function sendRegisterCode(Request $request, RegistrationVerificationService $verification): JsonResponse
    {
        $request->merge(['email' => $verification->normalizeEmail($request->input('email'))]);

        $data = $request->validate([
            'email' => 'required|email|max:191',
        ], [
            'email.required' => '请输入邮箱',
            'email.email' => '邮箱格式不正确',
            'email.max' => '邮箱长度不能超过 191 个字符',
        ]);

        try {
            $result = $verification->sendRegistrationCode($data['email'], $request->ip());
        } catch (RegistrationVerificationException $e) {
            $response = $this->fail($e->getMessage(), $e->status);
            if ($e->retryAfter !== null && $e->retryAfter > 0) {
                $response->headers->set('Retry-After', (string) $e->retryAfter);
                $payload = $response->getData(true);
                $payload['data'] = ['retry_after' => $e->retryAfter];
                $response->setData($payload);
            }

            return $response;
        }

        return $this->success($result, '验证码已发送，请查收邮箱');
    }

    public function register(Request $request, RegistrationVerificationService $verification): JsonResponse
    {
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'email' => $verification->normalizeEmail($request->input('email')),
            'code' => trim((string) $request->input('code')),
            'invite_code' => trim((string) $request->input('invite_code')) ?: null,
        ]);

        $data = $request->validate([
            'name' => 'required|string|max:191',
            'email' => 'required|email|max:191|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
            'invite_code' => 'nullable|string|max:32|exists:users,invite_code',
            'tenant_id' => 'nullable|integer|exists:tenants,id',
        ], [
            'name.required' => '请输入昵称',
            'name.max' => '昵称长度不能超过 191 个字符',
            'email.required' => '请输入邮箱',
            'email.email' => '邮箱格式不正确',
            'email.unique' => '该邮箱已注册，请直接登录',
            'password.required' => '请输入密码',
            'password.min' => '密码至少 8 位',
            'password.confirmed' => '两次输入的密码不一致',
            'code.required' => '请输入邮箱验证码',
            'code.regex' => '邮箱验证码为 6 位数字',
            'invite_code.exists' => '邀请码无效',
        ]);

        $inviter = ! empty($data['invite_code'])
            ? User::where('invite_code', $data['invite_code'])->first()
            : null;

        // 未指定租户时：优先继承邀请人租户，否则落到默认平台租户，
        // 保证新用户登录后能看到平台内容（否则 tenant_id=null 只能看到平台全局角色）。
        $tenantId = $data['tenant_id']
            ?? $inviter?->tenant_id
            ?? Tenant::query()->where('slug', 'default')->value('id')
            ?? Tenant::query()->where('status', 'active')->orderBy('id')->value('id');

        try {
            // 校验并一次性消费验证码；创建用户与消费验证码在同一事务内，任一步失败都会回滚
            [$user, $plainTextToken] = $verification->consumeForRegistration(
                $data['email'],
                $data['code'],
                function () use ($data, $tenantId, $inviter, $request): array {
                    $user = User::create([
                        'name' => $data['name'],
                        'email' => $data['email'],
                        'password' => Hash::make($data['password']),
                        'tenant_id' => $tenantId,
                        'invited_by' => $inviter?->id,
                        'invite_code' => 'u'.Str::lower(Str::random(9)),
                        'level' => 1,
                        'level_name' => '初入朱门',
                        'email_verified_at' => now(),
                    ]);

                    UserProfile::firstOrCreate(['user_id' => $user->id], [
                        'display_name' => $user->name,
                    ]);
                    WalletAccount::firstOrCreate(['user_id' => $user->id]);
                    if ($inviter) {
                        app(TaskProgressService::class)->bump($inviter, 'invite', 1);
                    }

                    $token = $user->createToken(
                        'xiangcaoai-'.Str::limit($request->userAgent() ?? 'web', 40),
                        $this->abilitiesFor($user),
                    );

                    return [$user, $token->plainTextToken];
                },
            );
        } catch (RegistrationVerificationException $e) {
            return $this->fail($e->getMessage(), $e->status);
        }

        Auth::login($user);

        return $this->success([
            'user' => new UserResource($user->load(['profile', 'wallet'])),
            'token' => $plainTextToken,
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
