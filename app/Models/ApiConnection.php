<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ApiConnection extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'api_connections';

    protected $guarded = [];

    protected $casts = [
        'headers' => 'array',
        'options' => 'array',
        'reverse_proxy' => 'bool',
        'api_key_encrypted' => 'encrypted',
        'proxy_password_encrypted' => 'encrypted',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function presets()
    {
        return $this->hasMany(ModelPreset::class);
    }
}
