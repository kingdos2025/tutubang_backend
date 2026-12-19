<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Tenant extends Model
{
    use BelongsToTenant;

    protected $table = 'tenants';

    protected $guarded = [];

    protected $casts = [
        'settings' => 'array',
        'status' => 'string',
    ];

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }
}
