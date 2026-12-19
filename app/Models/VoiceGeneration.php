<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoiceGeneration extends Model
{
    protected $table = 'voice_generations';

    protected $guarded = [];

    protected $casts = [
        'speed' => 'float',
        'volume' => 'float',
        'pitch' => 'integer',
        'file_size' => 'integer',
        'duration_ms' => 'integer',
        'latency_ms' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
