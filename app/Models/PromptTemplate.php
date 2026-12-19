<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PromptTemplate extends Model
{
    use BelongsToTenant;

    protected $table = 'prompt_templates';

    protected $guarded = [];

    protected $casts = [
        'variables' => 'array',
        'is_active' => 'bool',
    ];
}
