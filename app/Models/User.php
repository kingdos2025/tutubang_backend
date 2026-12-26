<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

// 注意：OrderController 支付成功后会 $user->update(['vip_until' => …])，
// AuthController::register 会写入 invite_code / invited_by；这些字段必须在 Fillable 内，
// 否则会被静默丢弃（曾导致会员到期时间写入失败）。写入入口均来自已校验数据。
#[Fillable([
    'name', 'email', 'password', 'tenant_id', 'phone', 'avatar',
    'invite_code', 'invited_by', 'role', 'status', 'level', 'level_name',
    'level_progress', 'diamonds', 'coins', 'vip_until', 'preferences', 'last_login_at',
    'email_verified_at',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'vip_until' => 'datetime',
            'last_login_at' => 'datetime',
            'preferences' => 'array',
        ];
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, ['super_admin', 'admin'], true);
    }

    public function isCreator(): bool
    {
        return $this->isAdmin() || $this->role === 'creator';
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function profile()
    {
        return $this->hasOne(UserProfile::class);
    }

    public function wallet()
    {
        return $this->hasOne(WalletAccount::class);
    }

    public function memberships()
    {
        return $this->hasMany(UserMembership::class);
    }

    /** 作者榜统计用：该用户创建的角色卡 */
    public function characters()
    {
        return $this->hasMany(Character::class, 'creator_id');
    }

    /** 我关注的人 */
    public function follows()
    {
        return $this->hasMany(UserFollow::class, 'user_id');
    }

    /** 关注我的人（粉丝） */
    public function followers()
    {
        return $this->hasMany(UserFollow::class, 'target_user_id');
    }

    public function favorites()
    {
        return $this->hasMany(UserFavorite::class, 'user_id');
    }
}
