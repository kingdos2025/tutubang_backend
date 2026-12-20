<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatMessage extends Model
{
    protected $table = 'chat_messages';

    protected $guarded = [];

    protected $casts = [
        'swipes' => 'array',
        'meta' => 'array',
        'cost' => 'decimal:6',
    ];

    public function session()
    {
        return $this->belongsTo(ChatSession::class, 'session_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** 这条回复专属的 AI 创作产物（翻译 / 生图 / 语音），按生成顺序排列 */
    public function creations()
    {
        return $this->hasMany(MessageCreation::class, 'chat_message_id')->orderBy('id');
    }
}
