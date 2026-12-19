<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PaymentChannel extends Model
{
    use BelongsToTenant;

    protected $table = 'payment_channels';

    protected $guarded = [];

    protected $casts = [
        'config_encrypted' => 'encrypted:array',
        'currencies' => 'array',
        'enabled' => 'bool',
        'sandbox' => 'bool',
    ];
}
