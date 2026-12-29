<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CharacterVoiceBinding extends Model
{
    use BelongsToTenant;

    protected $table = 'character_voice_bindings';

    protected $guarded = [];

    public function character()
    {
        return $this->belongsTo(Character::class);
    }
}
