<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiBillingRecord extends Model
{
    protected $table = 'ai_billing_records';

    protected $guarded = [];

    protected $casts = [
        'pricing_snapshot' => 'array',
        'hold_allocations' => 'array',
        'estimated_points' => 'integer',
        'input_tokens' => 'integer',
        'cached_input_tokens' => 'integer',
        'cache_write_tokens' => 'integer',
        'output_tokens' => 'integer',
        'reasoning_tokens' => 'integer',
        'total_tokens' => 'integer',
        'unit_count' => 'float',
        'raw_points' => 'float',
        'rounded_points' => 'integer',
        'charged_coins' => 'integer',
        'charged_diamonds' => 'integer',
        'held_coins' => 'integer',
        'held_diamonds' => 'integer',
        'held_credit_points' => 'integer',
        'uncovered_points' => 'integer',
        'overdraft_points' => 'integer',
        'revenue_usd' => 'float',
        'held_at' => 'datetime',
        'hold_expires_at' => 'datetime',
        'settled_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
