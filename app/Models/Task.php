<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Task extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'tasks';

    protected $guarded = [];

    protected $casts = [
        'trigger_config' => 'array',
        'vip_only' => 'bool',
        'is_active' => 'bool',
    ];

    public function userTasks()
    {
        return $this->hasMany(UserTask::class);
    }
}
