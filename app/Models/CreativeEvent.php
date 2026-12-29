<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreativeEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'creative_events';

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'seq' => 'integer',
    ];

    public function run()
    {
        return $this->belongsTo(CreativeRun::class, 'creative_run_id');
    }
}
