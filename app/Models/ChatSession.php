<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ChatSession extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'chat_sessions';

    protected $guarded = [];

    protected $casts = [
        'world_book_ids' => 'array',
        'context' => 'array',
        'total_cost' => 'decimal:6',
        'last_message_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function character()
    {
        return $this->belongsTo(Character::class);
    }

    public function preset()
    {
        return $this->belongsTo(ModelPreset::class);
    }

    public function connection()
    {
        return $this->belongsTo(ApiConnection::class, 'api_connection_id');
    }

    public function messages()
    {
        return $this->hasMany(ChatMessage::class, 'session_id');
    }
}
