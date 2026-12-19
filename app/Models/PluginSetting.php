<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PluginSetting extends Model
{
    use BelongsToTenant;

    protected $table = 'plugin_settings';

    protected $guarded = [];

    protected $casts = [
        'settings' => 'array',
        'enabled' => 'bool',
    ];

    public function plugin()
    {
        return $this->belongsTo(Plugin::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
