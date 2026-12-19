<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Plugin extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'plugins';

    protected $guarded = [];

    protected $casts = [
        'config' => 'array',
        'permissions' => 'array',
        'enabled' => 'bool',
    ];

    public function settings()
    {
        return $this->hasMany(PluginSetting::class);
    }
}
