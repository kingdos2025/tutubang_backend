<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MembershipPlan extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'membership_plans';

    protected $guarded = [];

    protected $casts = [
        'features' => 'array',
        'price' => 'decimal:2',
        'hot' => 'bool',
    ];

    public function memberships()
    {
        return $this->hasMany(UserMembership::class, 'plan_id');
    }
}
