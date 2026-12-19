<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Tag extends Model
{
    use BelongsToTenant;

    protected $table = 'tags';

    protected $guarded = [];

    public function characters()
    {
        return $this->belongsToMany(Character::class, 'character_tag');
    }
}
