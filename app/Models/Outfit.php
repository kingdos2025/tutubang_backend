<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Outfit extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'outfits';

    protected $guarded = [];

    protected $casts = [
        'owner_character_id' => 'integer',
        'sort_order' => 'integer',
    ];

    public function ownerCharacter()
    {
        return $this->belongsTo(Character::class, 'owner_character_id');
    }
}
