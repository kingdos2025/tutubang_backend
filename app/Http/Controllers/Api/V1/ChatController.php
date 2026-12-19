<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ChatMessageCreated;
use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\ChatMessageResource;
use App\Http\Resources\Api\V1\ChatSessionResource;
use App\Models\ApiConnection;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Services\TaskProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatController extends ApiController
{
    protected function query()
    {
        return $this->scopedQuery(ChatSession::class, true)
            ->with(['character'])
            ->orderByDesc('last_message_at');
    }

    public function index(): JsonResponse
    {
        $perPage = min(max(request()->integer('per_page', 20), 1), 100);

        return $this->success(ChatSessionResource::collection($this->query()->paginate($perPage)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'character_id' => 'nullable|integer|exists:characters,id',
            'preset_id' => 'nullable|integer|exists:model_presets,id',
            'api_connection_id' => 'nullable|integer|exists:api_connections,id',
            'title' => 'nullable|string|max:191',
            'world_book_ids' => 'nullable|array',
            'context' => 'nullable|array',
        ]);
        $data['user_id'] = $this->user()->id;
        $data['tenant_id'] = $this->tenantId();
        $session = ChatSession::create($data);
        $this->broadcastSession('create', $session);

        return $this->success(new ChatSessionResource($session->load('character')), '会话已创建', 201);
    }

    public function show(int $id): JsonResponse
    {
        $session = $this->query()->findOrFail($id);

        return $this->success(new ChatSessionResource($session));
    }

    public function messages(int $id): JsonResponse
    {
        $session = $this->query()->findOrFail($id);
        $messages = $session->messages()->orderBy('id')->paginate(min(max(request()->integer('per_page', 50), 1), 200));

        return $this->success(ChatMessageResource::collection($messages));
    }

    /**
     * 发送消息：用户消息先落库，再以 SSE 把上游模型的流式增量透传给前端，
     * 结束时把助手回复（以及 reasoning_content、延迟）写入 chat_messages。
     */
    public function send(int $id, Request $request): StreamedResponse
    {
        $session = $this->query()->findOrFail($id);
        $data = $request->validate([
            'content' => 'required|string|max:20000',
            'model' => 'nullable|string|max:64',
            'temperature' => 'nullable|numeric|min:0|max:1',
        ]);

        $userMessage = ChatMessage::create([
            'session_id' => $session->id,
            'user_id' => $this->user()->id,
            'role' => 'user',
            'content' => $data['content'],
            'status' => 'completed',
        ]);
        $this->broadcastMessage($session, $userMessage);

        // 真实动作推进任务：每发一条消息，chat_count 类任务进度 +1（达到目标 → 可领取）
        app(TaskProgressService::class)->bump($this->user(), 'chat_count', 1);

        $connection = $session->connection ?: ApiConnection::query()
            ->where(function ($q) {
                $q->whereNull('tenant_id')->orWhere('tenant_id', $this->tenantId());
            })
            ->where('status', 'active')
            ->orderBy('priority')
            ->first();

        if (! $connection || ! $connection->base_url) {
            return response()->stream(function () {
                $this->sse(['type' => 'error', 'message' => '未配置可用的模型 API 连接']);
            }, 200, $this->sseHeaders());
        }

        $payload = [
            'model' => $data['model'] ?? ($connection->default_model ?: 'gpt-4o-mini'),
            'messages' => $this->buildMessages($session, $data['content']),
            'temperature' => isset($data['temperature']) ? (float) $data['temperature'] : 0.8,
            'stream' => true,
        ];

        return response()->stream(function () use ($session, $connection, $payload) {
            $this->relayUpstream($session, $connection, $payload);
        }, 200, $this->sseHeaders());
    }

    public function stop(int $id): JsonResponse
    {
        $session = $this->query()->findOrFail($id);
        $session->messages()
            ->where('status', 'pending')
            ->update(['status' => 'stopped']);

        return $this->success(null, '已停止生成');
    }

    /**
     * 读取上游 OpenAI 兼容的 SSE（MiniMax /v1/chat/completions），逐 delta 转发；
     * 只透传 content，reasoning_content 仅累计后落到数据库列，不发给前端展示。
     */
    protected function relayUpstream(ChatSession $session, ApiConnection $connection, array $payload): void
    {
        $startedAt = microtime(true);
        $content = '';
        $reasoning = '';
        $finishReason = null;
        $error = null;
        $url = rtrim($connection->base_url, '/').'/chat/completions';

        try {
            $response = Http::withToken((string) $connection->api_key_encrypted)
                ->accept('text/event-stream')
                ->timeout(180)
                ->withOptions(['stream' => true])
                ->post($url, $payload);

            if (! $response->successful()) {
                $error = '上游接口返回 HTTP '.$response->status().': '.substr((string) $response->body(), 0, 300);
            } else {
                $body = $response->toPsrResponse()->getBody();
                $buffer = '';
                $metaSent = false;
                $eof = false;

                while (! $eof && $error === null) {
                    try {
                        $chunk = $body->read(4096);
                    } catch (\Throwable $readError) {
                        $error = substr($readError->getMessage(), 0, 300);
                        break;
                    }

                    if ($chunk === '') {
                        if ($body->eof()) {
                            break;
                        }
                        continue;
                    }

                    $buffer .= $chunk;
                    while (($pos = strpos($buffer, "\n")) !== false) {
                        $line = trim(substr($buffer, 0, $pos));
                        $buffer = substr($buffer, $pos + 1);
                        if ($line === '' || ! str_starts_with($line, 'data:')) {
                            continue;
                        }
                        $raw = trim(substr($line, 5));
                        if ($raw === '[DONE]') {
                            $eof = true;
                            break;
                        }
                        $json = json_decode($raw, true);
                        if (! is_array($json)) {
                            continue;
                        }
                        if (! empty($json['base_resp']['status_code'])) {
                            $error = (string) ($json['base_resp']['status_msg'] ?? '上游返回错误');
                            break;
                        }
                        if (isset($json['error'])) {
                            $err = $json['error'];
                            $error = is_array($err)
                                ? (string) ($err['message'] ?? json_encode($err, JSON_UNESCAPED_UNICODE))
                                : (string) $err;
                            break;
                        }

                        if (! $metaSent) {
                            $this->sse(['type' => 'meta', 'model' => $json['model'] ?? $payload['model']]);
                            $metaSent = true;
                        }

                        $choice = $json['choices'][0] ?? null;
                        if (! $choice) {
                            continue;
                        }
                        $delta = $choice['delta'] ?? [];
                        if (isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
                            $content .= $delta['content'];
                            $this->sse(['type' => 'delta', 'content' => $delta['content']]);
                        }
                        if (isset($delta['reasoning_content']) && is_string($delta['reasoning_content'])) {
                            $reasoning .= $delta['reasoning_content'];
                        }
                        if (! empty($choice['finish_reason'])) {
                            $finishReason = (string) $choice['finish_reason'];
                        }
                    }
                }

                if (! $metaSent && $error === null) {
                    $this->sse(['type' => 'meta', 'model' => $payload['model']]);
                }
            }
        } catch (\Throwable $e) {
            $error = $error ?? substr($e->getMessage(), 0, 500);
        }

        if ($error !== null && trim($content) === '') {
            $failed = ChatMessage::create([
                'session_id' => $session->id,
                'role' => 'assistant',
                'content' => '',
                'status' => 'failed',
                'error' => $error,
                'model' => $payload['model'],
                'provider' => $connection->provider,
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);
            $this->sse(['type' => 'error', 'message' => $error, 'message_id' => $failed->id]);

            return;
        }

        $assistant = ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => $content,
            'reasoning_content' => $reasoning !== '' ? $reasoning : null,
            'status' => $error === null ? 'completed' : 'stopped',
            'error' => $error,
            'model' => $payload['model'],
            'provider' => $connection->provider,
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);
        $session->forceFill([
            'message_count' => $session->messages()->count(),
            'last_message_at' => now(),
        ])->save();
        $this->broadcastMessage($session, $assistant);

        $this->sse([
            'type' => 'done',
            'message_id' => $assistant->id,
            'finish_reason' => $finishReason,
        ]);
    }

    protected function buildMessages(ChatSession $session, string $content): array
    {
        $character = $session->character;
        $system = $character?->system_prompt;
        if (! $system && $character) {
            $system = '你现在扮演'.$character->name.'。'.$character->description;
            if ($character->personality) {
                $system .= "\n性格：".$character->personality;
            }
            if ($character->scenario) {
                $system .= "\n场景：".$character->scenario;
            }
        }
        if ($session->preset?->system_prompt) {
            $system .= "\n".$session->preset->system_prompt;
        }

        $messages = [];
        if ($system) {
            $messages[] = ['role' => 'system', 'content' => $system];
        }
        foreach ($session->messages()->orderByDesc('id')->limit(20)->get()->reverse() as $message) {
            $messages[] = ['role' => $message->role, 'content' => $message->content];
        }
        $messages[] = ['role' => 'user', 'content' => $content];

        return $messages;
    }

    protected function broadcastSession(string $action, ChatSession $session): void
    {
        event(new ResourceChanged(
            resource: 'chat_sessions',
            action: $action,
            payload: ['id' => $session->id, 'title' => $session->title],
            tenantId: $session->tenant_id ? (int) $session->tenant_id : null,
            userId: $session->user_id,
        ));
    }

    protected function broadcastMessage(ChatSession $session, ChatMessage $message): void
    {
        event(new ChatMessageCreated(
            sessionId: $session->id,
            userId: $session->user_id,
            message: (new ChatMessageResource($message))->resolve(),
            tenantId: $session->tenant_id ? (int) $session->tenant_id : null,
        ));
    }

    protected function sse(array $payload): void
    {
        echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE)."\n\n";
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }

    protected function sseHeaders(): array
    {
        return [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ];
    }
}
