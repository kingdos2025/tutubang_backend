<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreativeItem extends Model
{
    protected $table = 'creative_items';

    protected $guarded = [];

    protected $casts = [
        'spec' => 'array',
        'position' => 'integer',
        'page_index' => 'integer',
        'billed_points' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function run()
    {
        return $this->belongsTo(CreativeRun::class, 'creative_run_id');
    }
}
