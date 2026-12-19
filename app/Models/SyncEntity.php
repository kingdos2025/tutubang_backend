<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class SyncEntity extends Model
{
    use BelongsToTenant;

    protected $table = 'sync_entities';

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
    ];
}
