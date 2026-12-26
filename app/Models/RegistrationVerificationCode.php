<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 邮箱注册验证码记录。
 *
 * 只保存验证码的 HMAC 摘要；同一邮箱只保留一条 active 记录（used_at / revoked_at 均为空）。
 */
class RegistrationVerificationCode extends Model
{
    protected $fillable = [
        'email',
        'code_hash',
        'attempts',
        'max_attempts',
        'expires_at',
        'used_at',
        'revoked_at',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
