<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CreativeRun extends Model
{
    use BelongsToTenant;

    protected $table = 'creative_runs';

    protected $guarded = [];

    protected $casts = [
        'params' => 'array',
        'result' => 'array',
        'total_items' => 'integer',
        'completed_items' => 'integer',
        'failed_items' => 'integer',
        'next_event_seq' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(CreativeItem::class)->orderBy('position');
    }

    public function events()
    {
        return $this->hasMany(CreativeEvent::class)->orderBy('seq');
    }

    public function message()
    {
        return $this->belongsTo(ChatMessage::class, 'chat_message_id');
    }

    public function session()
    {
        return $this->belongsTo(ChatSession::class, 'chat_session_id');
    }
}
