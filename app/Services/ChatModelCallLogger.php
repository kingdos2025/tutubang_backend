<?php

namespace App\Services;

use App\Models\ApiConnection;
use App\Models\ChatModelCallLog;
use App\Models\ChatSession;
use App\Models\ModelPreset;
use Illuminate\Support\Facades\Log;

/**
 * 对话调试器旁路记录器。
 *
 * 记录真正发往上游的 payload（对话为 PromptAssemblyService 组装后的 messages，
 * 生图提示词编译为 system + user 编译消息）、本次调用实际返回的完整正文 / 思考内容，
 * 以及结果摘要；不记录 API Key、请求头或上游地址。记录失败绝不能影响正常调用。
 */
class ChatModelCallLogger
{
    /**
     * 在调用上游前写入 pending 记录。
     *
     * @param  array<string, mixed>  $payload  实际发往 /chat/completions 的请求体
     */
    public function start(
        ChatSession $session,
        ApiConnection $connection,
        array $payload,
        string $callType,
        ?int $triggerMessageId = null,
        ?ModelPreset $preset = null,
    ): ?ChatModelCallLog {
        try {
            $messages = is_array($payload['messages'] ?? null) ? $payload['messages'] : [];
            $options = $payload;
            unset($options['messages']);

            $promptChars = 0;
            foreach ($messages as $message) {
                if (! is_array($message)) {
                    continue;
                }
                $content = $message['content'] ?? '';
                if (is_array($content)) {
                    $content = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
                }
                $promptChars += mb_strlen((string) $content);
            }

            $session->loadMissing(['user', 'character']);
            $user = $session->user;
            $character = $session->character;

            // 生图提示词编译使用服务端固定的导演提示词，不使用会话绑定的角色扮演预设。
            $usesConversationPreset = in_array($callType, ['send', 'regenerate'], true);

            return ChatModelCallLog::create([
                'chat_session_id' => $session->id,
                'chat_message_id' => $triggerMessageId,
                'user_id' => $session->user_id,
                'tenant_id' => $session->tenant_id,
                'character_id' => $session->character_id,
                'preset_id' => $usesConversationPreset ? ($preset?->id ?? $session->preset_id) : null,
                'api_connection_id' => $connection->id,
                'session_title' => $session->title,
                'user_name' => $user?->name,
                'user_email' => $user?->email,
                'character_name' => $character?->name,
                'preset_name' => $usesConversationPreset ? ($preset?->name ?? $session->preset?->name) : null,
                'provider' => $connection->provider,
                'model' => (string) ($payload['model'] ?? $connection->default_model ?? ''),
                'call_type' => $callType,
                'status' => 'pending',
                'message_count' => count($messages),
                'prompt_chars' => $promptChars,
                'request_payload' => $payload,
                'request_options' => $options,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Chat model call log start failed: '.$e->getMessage());

            return null;
        }
    }

    /**
     * 调用结束时补齐结果摘要。
     *
     * @param  array<string, mixed>  $attributes
     */
    public function finish(?ChatModelCallLog $log, array $attributes): void
    {
        if (! $log) {
            return;
        }

        try {
            $allowed = [
                'status',
                'assistant_message_id',
                'latency_ms',
                'total_tokens',
                'cost',
                'finish_reason',
                'output_chars',
                'reasoning_chars',
                'response_content',
                'response_reasoning',
                'error_message',
                'finished_at',
            ];
            $log->forceFill(array_intersect_key($attributes, array_flip($allowed)))->save();
        } catch (\Throwable $e) {
            Log::warning('Chat model call log finish failed: '.$e->getMessage(), ['call_log_id' => $log->id]);
        }
    }
}
