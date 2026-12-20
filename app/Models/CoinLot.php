<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CoinLot extends Model
{
    protected $table = 'coin_lots';

    protected $guarded = [];

    protected $casts = [
        'granted_amount' => 'integer',
        'remaining_amount' => 'integer',
        'locked_amount' => 'integer',
        'granted_at' => 'datetime',
        'expires_at' => 'datetime',
    ];
}
