<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ChatOutfitState extends Model
{
    use BelongsToTenant;

    protected $table = 'chat_outfit_states';

    protected $guarded = [];

    public function outfit()
    {
        return $this->belongsTo(Outfit::class);
    }

    public function session()
    {
        return $this->belongsTo(ChatSession::class, 'chat_session_id');
    }
}
