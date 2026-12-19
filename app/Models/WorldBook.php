<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class WorldBook extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'world_books';

    protected $guarded = [];

    protected $casts = [
        'settings' => 'array',
        'is_public' => 'bool',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function entries()
    {
        return $this->hasMany(WorldBookEntry::class, 'world_book_id');
    }

    public function characters()
    {
        return $this->belongsToMany(Character::class, 'character_world_book')->withPivot('sort_order');
    }
}
