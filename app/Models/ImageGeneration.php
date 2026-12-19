<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImageGeneration extends Model
{
    protected $table = 'image_generations';

    protected $guarded = [];

    protected $casts = [
        'files' => 'array',
        'prompt_optimizer' => 'bool',
        'n' => 'integer',
        'latency_ms' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
