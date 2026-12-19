<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Character extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'characters';

    protected $guarded = [];

    protected $casts = [
        'alternate_greetings' => 'array',
        'tags_raw' => 'array',
        'sprites' => 'array',
        'nsfw' => 'bool',
        'rating' => 'decimal:2',
        'published_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'character_tag');
    }

    public function worldBooks()
    {
        return $this->belongsToMany(WorldBook::class, 'character_world_book')->withPivot('sort_order');
    }

    public function sessions()
    {
        return $this->hasMany(ChatSession::class, 'character_id');
    }
}
