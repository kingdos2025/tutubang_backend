<?php

namespace App\Services;

use App\Exceptions\RegistrationVerificationException;
use App\Mail\RegistrationVerificationCode;
use App\Models\RegistrationVerificationCode as VerificationCode;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * 邮箱注册验证码：生成、限流、发信、校验与一次性消费。
 *
 * 约定：
 * - 验证码 6 位数字，默认 10 分钟有效、60 秒内不可重发；
 * - 同一个验证码最多尝试 5 次，重发后旧验证码立即失效；
 * - 验证码只存 HMAC-SHA256 摘要，不存明文；
 * - 发信失败时删除本次验证码记录，不占用冷却时间，允许用户立即重试。
 */
class RegistrationVerificationService
{
    public function normalizeEmail(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    /**
     * 避免线上仍是 MAIL_MAILER=log 时“发送成功”却没人收到邮件。
     */
    public function assertMailerReady(): void
    {
        if ((bool) config('registration.allow_log_mailer', false)) {
            return;
        }

        $mailer = strtolower((string) config('mail.default'));
        if (in_array($mailer, ['log', 'array'], true)) {
            throw new RegistrationVerificationException(
                '邮件服务尚未配置，暂时无法发送验证码，请联系管理员',
                503,
            );
        }

        $from = strtolower(trim((string) config('mail.from.address', '')));
        if ($from === '' || str_ends_with($from, '@example.com') || str_ends_with($from, '@localhost')) {
            throw new RegistrationVerificationException(
                '邮件发件地址尚未配置，暂时无法发送验证码，请联系管理员',
                503,
            );
        }
    }

    /**
     * @return array{expires_in:int,resend_after:int}
     */
    public function sendRegistrationCode(string $email, ?string $ipAddress = null): array
    {
        $email = $this->normalizeEmail($email);
        $this->assertMailerReady();

        if ($this->emailExists($email)) {
            throw new RegistrationVerificationException('该邮箱已注册，请直接登录', 422);
        }

        $lock = Cache::lock('registration-code:send:'.sha1($email), 15);
        try {
            return $lock->block(5, fn (): array => $this->createAndSendCode($email, $ipAddress));
        } catch (LockTimeoutException) {
            throw new RegistrationVerificationException('验证码请求处理中，请稍后再试', 429, 5);
        }
    }

    /**
     * 在事务内校验验证码并执行注册回调；校验通过后验证码标记为已使用。
     * 失败次数会随事务提交保留；注册回调抛错时整个事务回滚，验证码不会被消耗。
     *
     * @param  callable(VerificationCode): mixed  $onVerified
     */
    public function consumeForRegistration(string $email, string $code, callable $onVerified): mixed
    {
        $email = $this->normalizeEmail($email);

        $result = DB::transaction(function () use ($email, $code, $onVerified): array {
            /** @var VerificationCode|null $record */
            $record = VerificationCode::query()
                ->where('email', $email)
                ->whereNull('used_at')
                ->whereNull('revoked_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $now = now();
            if (! $record) {
                return ['ok' => false, 'status' => 422, 'message' => '请先获取邮箱验证码'];
            }

            if ($record->expires_at->getTimestamp() <= $now->getTimestamp()) {
                $record->forceFill(['revoked_at' => $now])->save();

                return ['ok' => false, 'status' => 422, 'message' => '验证码已过期，请重新获取'];
            }

            $maxAttempts = max(1, (int) ($record->max_attempts ?: config('registration.max_attempts', 5)));
            if ($record->attempts >= $maxAttempts) {
                $record->forceFill(['revoked_at' => $now])->save();

                return ['ok' => false, 'status' => 422, 'message' => '验证码错误次数过多，请重新获取验证码'];
            }

            if (! hash_equals((string) $record->code_hash, $this->hashCode($code))) {
                $attempts = $record->attempts + 1;
                $remaining = $maxAttempts - $attempts;
                $record->forceFill([
                    'attempts' => $attempts,
                    'revoked_at' => $remaining <= 0 ? $now : $record->revoked_at,
                ])->save();

                return [
                    'ok' => false,
                    'status' => 422,
                    'message' => $remaining > 0
                        ? "验证码不正确，还可尝试 {$remaining} 次"
                        : '验证码错误次数过多，请重新获取验证码',
                ];
            }

            $record->forceFill([
                'attempts' => $record->attempts + 1,
                'used_at' => $now,
            ])->save();

            return ['ok' => true, 'value' => $onVerified($record)];
        });

        if (! $result['ok']) {
            throw new RegistrationVerificationException((string) $result['message'], (int) $result['status']);
        }

        return $result['value'];
    }

    /**
     * @return array{expires_in:int,resend_after:int}
     */
    private function createAndSendCode(string $email, ?string $ipAddress): array
    {
        $cooldown = max(1, (int) config('registration.resend_cooldown_seconds', 60));
        $ttl = max(1, (int) config('registration.code_ttl_minutes', 10));
        $now = now();

        $latest = VerificationCode::query()
            ->where('email', $email)
            ->orderByDesc('id')
            ->first();

        if ($latest && $latest->created_at) {
            $availableAt = $latest->created_at->getTimestamp() + $cooldown;
            $retryAfter = $availableAt - $now->getTimestamp();
            if ($retryAfter > 0) {
                throw new RegistrationVerificationException(
                    "验证码发送过于频繁，请 {$retryAfter} 秒后再试",
                    429,
                    $retryAfter,
                );
            }
        }

        $emailMax = max(1, (int) config('registration.max_sends_per_email_per_day', 10));
        $emailCount = VerificationCode::query()
            ->where('email', $email)
            ->where('created_at', '>=', $now->copy()->subDay())
            ->count();
        if ($emailCount >= $emailMax) {
            throw new RegistrationVerificationException('该邮箱今日获取验证码次数已达上限，请明天再试', 429);
        }

        $ipMax = max(1, (int) config('registration.max_sends_per_ip_per_hour', 20));
        if ($ipAddress) {
            $ipCount = VerificationCode::query()
                ->where('ip_address', $ipAddress)
                ->where('created_at', '>=', $now->copy()->subHour())
                ->count();
            if ($ipCount >= $ipMax) {
                throw new RegistrationVerificationException('当前网络获取验证码过于频繁，请稍后再试', 429);
            }
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $codeHash = $this->hashCode($code);

        /** @var VerificationCode $record */
        $record = DB::transaction(function () use ($email, $codeHash, $ttl, $ipAddress, $now): VerificationCode {
            // 重发后旧验证码立即失效
            VerificationCode::query()
                ->where('email', $email)
                ->whereNull('used_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $now]);

            return VerificationCode::query()->create([
                'email' => $email,
                'code_hash' => $codeHash,
                'attempts' => 0,
                'max_attempts' => max(1, (int) config('registration.max_attempts', 5)),
                'expires_at' => $now->copy()->addMinutes($ttl),
                'ip_address' => $ipAddress,
            ]);
        });

        try {
            // 同步发送：生产队列可能没有 worker，必须让用户等邮件真正交给邮件服务器
            Mail::to($email)->send(new RegistrationVerificationCode($code, $ttl));
        } catch (Throwable $e) {
            // 未送达的验证码不占用冷却与次数，允许用户立即重试
            $record->delete();
            Log::error('注册验证码邮件发送失败', [
                'email' => $this->maskEmail($email),
                'error' => get_class($e),
                'reason' => mb_substr($e->getMessage(), 0, 300),
            ]);

            throw new RegistrationVerificationException('验证码邮件发送失败，请稍后重试或联系管理员', 502);
        }

        return [
            'expires_in' => $ttl * 60,
            'resend_after' => $cooldown,
        ];
    }

    private function emailExists(string $email): bool
    {
        // 软删除的账号仍占用唯一邮箱，不能给它们发注册验证码
        return User::withTrashed()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->exists();
    }

    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 2).'***@'.$domain;
    }
}
