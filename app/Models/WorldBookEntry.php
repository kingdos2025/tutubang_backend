<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorldBookEntry extends Model
{
    protected $table = 'world_book_entries';

    protected $guarded = [];

    protected $casts = [
        'keys' => 'array',
        'keysecondary' => 'array',
        'constant' => 'bool',
        'selective' => 'bool',
        'disable' => 'bool',
        'add_memo' => 'bool',
        'group_override' => 'bool',
        'use_probability' => 'bool',
        'vectorized' => 'bool',
        'exclude_recursion' => 'bool',
        'prevent_recursion' => 'bool',
        'delay_until_recursion' => 'bool',
        'case_sensitive' => 'bool',
        'match_whole_words' => 'bool',
        'use_group_scoring' => 'bool',
    ];

    public function book()
    {
        return $this->belongsTo(WorldBook::class, 'world_book_id');
    }
}
