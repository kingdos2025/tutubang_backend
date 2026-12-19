<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ModelPreset extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'model_presets';

    protected $guarded = [];

    protected $casts = [
        'parameters' => 'array',
        'prompts' => 'array',
        'prompt_order' => 'array',
        'is_default' => 'bool',
        'is_public' => 'bool',
    ];

    public function connection()
    {
        return $this->belongsTo(ApiConnection::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
