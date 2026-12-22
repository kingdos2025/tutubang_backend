<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WalletAccount extends Model
{
    protected $table = 'wallet_accounts';

    protected $guarded = [];

    protected $casts = [
        'diamonds' => 'integer',
        'coins' => 'integer',
        'locked_diamonds' => 'integer',
        'locked_coins' => 'integer',
        'billing_debt' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function transactions()
    {
        return $this->hasMany(WalletTransaction::class, 'wallet_id');
    }
}
