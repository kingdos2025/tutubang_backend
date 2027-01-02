<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\ApiController;
use App\Models\ChatModelCallLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 对话调试器（仅超级管理员）。
 *
 * 列表只返回摘要，完整最终提示词与请求体只在详情接口下发。
 */
class ChatDebuggerController extends ApiController
{
    private const MAX_PER_PAGE = 100;

    public function index(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin();

        $request->validate([
            'session_id' => 'nullable|integer|min:1',
            'status' => 'nullable|in:pending,completed,failed,stopped',
            'call_type' => 'nullable|in:send,regenerate,image_prompt',
            'model' => 'nullable|string|max:128',
            'search' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:'.self::MAX_PER_PAGE,
        ]);

        // 进程异常退出 / 客户端断开时可能收不到完成回调，避免记录永远停在“进行中”。
        ChatModelCallLog::query()
            ->where('status', 'pending')
            ->where('created_at', '<', now()->subMinutes(15))
            ->update([
                'status' => 'failed',
                'error_message' => '记录未收到完成回调（可能连接中断或进程异常退出）',
                'finished_at' => now(),
            ]);

        $query = ChatModelCallLog::query();

        if ($request->filled('session_id')) {
            $query->where('chat_session_id', $request->integer('session_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('call_type')) {
            $query->where('call_type', (string) $request->input('call_type'));
        }
        if ($request->filled('model')) {
            $query->where('model', trim((string) $request->input('model')));
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            if ($search !== '') {
                $keyword = '%'.$search.'%';
                $query->where(function ($builder) use ($keyword, $search): void {
                    $builder->where('session_title', 'like', $keyword)
                        ->orWhere('user_name', 'like', $keyword)
                        ->orWhere('user_email', 'like', $keyword)
                        ->orWhere('character_name', 'like', $keyword)
                        ->orWhere('preset_name', 'like', $keyword)
                        ->orWhere('model', 'like', $keyword);
                    if (ctype_digit($search)) {
                        $builder->orWhere('id', (int) $search)
                            ->orWhere('chat_session_id', (int) $search);
                    }
                });
            }
        }

        $perPage = min(max($request->integer('per_page', 30), 1), self::MAX_PER_PAGE);
        $paginator = $query->orderByDesc('id')->paginate($perPage);

        return $this->success([
            'items' => collect($paginator->items())
                ->map(fn (ChatModelCallLog $log) => $this->row($log))
                ->all(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $this->authorizeSuperAdmin();

        $log = ChatModelCallLog::findOrFail($id);
        $data = $this->row($log);
        $data['request'] = is_array($log->request_payload) ? $log->request_payload : [];
        $data['request_options'] = is_array($log->request_options) ? $log->request_options : [];
        $data['response'] = [
            'content' => $log->response_content,
            'reasoning_content' => $log->response_reasoning,
        ];

        return $this->success($data);
    }

    private function authorizeSuperAdmin(): void
    {
        $user = $this->user();
        if (! $user || ! $user->isSuperAdmin()) {
            abort(403, '需要超级管理员权限');
        }
    }

    /** @return array<string, mixed> */
    private function row(ChatModelCallLog $log): array
    {
        $options = is_array($log->request_options) ? $log->request_options : [];
        $temperature = $options['temperature'] ?? null;
        $maxTokens = $options['max_tokens'] ?? null;

        return [
            'id' => $log->id,
            'chat_session_id' => $log->chat_session_id,
            'chat_message_id' => $log->chat_message_id,
            'assistant_message_id' => $log->assistant_message_id,
            'session_title' => $log->session_title,
            'user_id' => $log->user_id,
            'user_name' => $log->user_name,
            'user_email' => $log->user_email,
            'character_id' => $log->character_id,
            'character_name' => $log->character_name,
            'preset_id' => $log->preset_id,
            'preset_name' => $log->preset_name,
            'api_connection_id' => $log->api_connection_id,
            'provider' => $log->provider,
            'model' => $log->model,
            'call_type' => $log->call_type,
            'status' => $log->status,
            'message_count' => (int) $log->message_count,
            'prompt_chars' => (int) $log->prompt_chars,
            'temperature' => is_numeric($temperature) ? (float) $temperature : null,
            'max_tokens' => is_numeric($maxTokens) ? (int) $maxTokens : null,
            'latency_ms' => $log->latency_ms !== null ? (int) $log->latency_ms : null,
            'total_tokens' => (int) $log->total_tokens,
            'cost' => $log->cost !== null ? (float) $log->cost : null,
            'finish_reason' => $log->finish_reason,
            'output_chars' => (int) $log->output_chars,
            'reasoning_chars' => (int) $log->reasoning_chars,
            'error_message' => $log->error_message,
            'created_at' => optional($log->created_at)->toISOString(),
            'finished_at' => optional($log->finished_at)->toISOString(),
        ];
    }
}
