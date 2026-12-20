<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MessageCreation extends Model
{
    protected $table = 'message_creations';

    protected $guarded = [];

    protected $casts = [
        'params' => 'array',
        'result' => 'array',
        'latency_ms' => 'integer',
    ];

    public function message()
    {
        return $this->belongsTo(ChatMessage::class, 'chat_message_id');
    }

    public function session()
    {
        return $this->belongsTo(ChatSession::class, 'chat_session_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
