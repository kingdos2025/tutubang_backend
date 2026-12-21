<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaxonomyTerm extends Model
{
    protected $table = 'taxonomy_terms';

    protected $guarded = [];

    protected $casts = [
        'sort_order' => 'integer',
        'is_active' => 'bool',
    ];

    public function characters()
    {
        return $this->belongsToMany(Character::class, 'character_taxonomy_term', 'taxonomy_term_id', 'character_id')
            ->withPivot(['source', 'confidence', 'model', 'classified_at'])
            ->withTimestamps();
    }
}
