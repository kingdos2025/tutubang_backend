<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiModelPrice extends Model
{
    protected $table = 'ai_model_prices';

    protected $guarded = [];

    protected $casts = [
        'input_price' => 'float',
        'output_price' => 'float',
        'cache_read_price' => 'float',
        'cache_write_price' => 'float',
        'unit_price' => 'float',
        'is_active' => 'boolean',
    ];
}
