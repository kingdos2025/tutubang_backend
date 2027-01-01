<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 对话调试器记录：一次真实上游模型调用的最终提示词、请求参数、完整输出与结果摘要。
 *
 * @property array|null $request_payload
 * @property array|null $request_options
 * @property string|null $response_content
 * @property string|null $response_reasoning
 */
class ChatModelCallLog extends Model
{
    protected $table = 'chat_model_call_logs';

    protected $guarded = [];

    protected $casts = [
        'request_payload' => 'array',
        'request_options' => 'array',
        'message_count' => 'integer',
        'prompt_chars' => 'integer',
        'latency_ms' => 'integer',
        'total_tokens' => 'integer',
        'cost' => 'decimal:6',
        'output_chars' => 'integer',
        'reasoning_chars' => 'integer',
        'finished_at' => 'datetime',
    ];

    public function session()
    {
        return $this->belongsTo(ChatSession::class, 'chat_session_id')->withTrashed();
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function character()
    {
        return $this->belongsTo(Character::class)->withTrashed();
    }
}
