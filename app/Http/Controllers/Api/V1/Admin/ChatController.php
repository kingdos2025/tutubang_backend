<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Events\ResourceChanged;
use App\Http\Controllers\Api\V1\ApiController;
use App\Models\ChatMessage;
use App\Models\ChatModelCallLog;
use App\Models\ChatSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 管理台：用户对话管理。
 *
 * 用户侧 DELETE /chats/{id} 仅做软删除；管理台可以查看全部会话（含软删除回收站），
 * 并执行「彻底删除」：物理删除 chat_sessions 记录及其全部 chat_messages，不可恢复。
 */
class ChatController extends ApiController
{
    private const MAX_PER_PAGE = 100;

    private const MAX_DETAIL_MESSAGES = 500;

    /**
     * GET /api/v1/admin/chats
     * 支持 user_id / character_id / status / trashed(with|without|only) / search / page / per_page。
     */
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin();

        $request->validate([
            'user_id' => 'nullable|integer',
            'character_id' => 'nullable|integer',
            'status' => 'nullable|in:active,archived',
            'trashed' => 'nullable|in:with,without,only',
            'search' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:'.self::MAX_PER_PAGE,
        ]);

        $query = ChatSession::withTrashed()
            ->with([
                'user' => fn ($relation) => $relation
                    ->withTrashed()
                    ->select(['id', 'name', 'email', 'role', 'avatar', 'deleted_at']),
                'character' => fn ($relation) => $relation
                    ->withTrashed()
                    ->select(['id', 'name', 'cover_url', 'avatar_url', 'deleted_at']),
            ])
            ->withCount('messages');

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }
        if ($request->filled('character_id')) {
            $query->where('character_id', $request->integer('character_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        $trashed = (string) $request->input('trashed', 'with');
        if ($trashed === 'only') {
            $query->onlyTrashed();
        } elseif ($trashed === 'without') {
            $query->withoutTrashed();
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            if ($search !== '') {
                $keyword = '%'.$search.'%';
                $query->where(function ($builder) use ($keyword, $search): void {
                    $builder->where('title', 'like', $keyword)
                        ->orWhereHas('user', function ($user) use ($keyword): void {
                            $user->withTrashed()
                                ->where('name', 'like', $keyword)
                                ->orWhere('email', 'like', $keyword);
                        })
                        ->orWhereHas('character', function ($character) use ($keyword): void {
                            $character->withTrashed()->where('name', 'like', $keyword);
                        });
                    if (ctype_digit($search)) {
                        $builder->orWhere('id', (int) $search);
                    }
                });
            }
        }

        $perPage = min(max($request->integer('per_page', 50), 1), self::MAX_PER_PAGE);
        $paginator = $query
            ->orderByDesc('last_message_at')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return $this->success([
            'items' => collect($paginator->items())
                ->map(fn (ChatSession $session) => $this->sessionRow($session))
                ->all(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
        ]);
    }

    /**
     * GET /api/v1/admin/chats/{id}
     * 查看会话详情与最近的消息（最多 500 条，按时间正序）。
     */
    public function show(int $id): JsonResponse
    {
        $this->requireAdmin();

        $session = ChatSession::withTrashed()
            ->with([
                'user' => fn ($relation) => $relation
                    ->withTrashed()
                    ->select(['id', 'name', 'email', 'role', 'avatar', 'deleted_at']),
                'character' => fn ($relation) => $relation
                    ->withTrashed()
                    ->select(['id', 'name', 'cover_url', 'avatar_url', 'deleted_at']),
            ])
            ->withCount('messages')
            ->findOrFail($id);

        $messages = $session->messages()
            ->orderByDesc('id')
            ->limit(self::MAX_DETAIL_MESSAGES)
            ->get()
            ->reverse()
            ->values();
        $total = (int) ($session->messages_count ?? $messages->count());

        return $this->success([
            'session' => $this->sessionRow($session),
            'messages' => $messages->map(fn (ChatMessage $message) => [
                'id' => $message->id,
                'role' => $message->role,
                'content' => $message->content,
                'reasoning_content' => $message->reasoning_content,
                'status' => $message->status,
                'error' => $message->error,
                'model' => $message->model,
                'provider' => $message->provider,
                'tokens' => (int) $message->tokens,
                'latency_ms' => $message->latency_ms,
                'created_at' => optional($message->created_at)->toISOString(),
            ])->all(),
            'messages_total' => $total,
            'messages_truncated' => $total > self::MAX_DETAIL_MESSAGES,
        ]);
    }

    /**
     * DELETE /api/v1/admin/chats/{id}
     * 彻底删除会话及其全部消息（含已软删除 / 未软删除的会话）。
     */
    public function destroy(int $id): JsonResponse
    {
        $this->requireAdmin();

        $session = ChatSession::withTrashed()->withCount('messages')->findOrFail($id);
        $messagesDeleted = (int) ($session->messages_count ?? 0);

        DB::transaction(function () use ($session): void {
            // ChatMessage 没有 SoftDeletes，这里直接物理删除全部消息。
            $session->messages()->delete();
            // 对话调试记录同样包含完整提示词与历史消息，彻底删除会话时一并物理清除。
            if (Schema::hasTable('chat_model_call_logs')) {
                ChatModelCallLog::where('chat_session_id', $session->id)->delete();
            }
            // 绕过 SoftDeletes，把会话记录本身从 chat_sessions 中物理删除。
            $session->forceDelete();
        });

        $this->audit('chat.force_delete', 'chat_session', $id, [
            'session_id' => $id,
            'user_id' => $session->user_id,
            'character_id' => $session->character_id,
            'title' => $session->title,
            'messages_deleted' => $messagesDeleted,
            'was_trashed' => $session->trashed(),
        ]);

        event(new ResourceChanged(
            resource: 'chat_sessions',
            action: 'delete',
            payload: ['id' => $id, 'force_deleted' => true],
            tenantId: $session->tenant_id ? (int) $session->tenant_id : null,
            userId: (int) $session->user_id,
        ));

        return $this->success([
            'id' => $id,
            'messages_deleted' => $messagesDeleted,
        ], '对话已彻底删除');
    }

    private function sessionRow(ChatSession $session): array
    {
        $user = $session->relationLoaded('user') ? $session->user : null;
        $character = $session->relationLoaded('character') ? $session->character : null;
        $messageCount = $session->messages_count ?? $session->message_count ?? 0;

        return [
            'id' => $session->id,
            'tenant_id' => $session->tenant_id,
            'user_id' => $session->user_id,
            'character_id' => $session->character_id,
            'title' => $session->title,
            'status' => $session->status,
            'trashed' => $session->trashed(),
            'message_count' => (int) $messageCount,
            'stored_message_count' => (int) ($session->message_count ?? 0),
            'last_message_at' => optional($session->last_message_at)->toISOString(),
            'deleted_at' => optional($session->deleted_at)->toISOString(),
            'created_at' => optional($session->created_at)->toISOString(),
            'updated_at' => optional($session->updated_at)->toISOString(),
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'avatar' => $user->avatar,
                'deleted_at' => optional($user->deleted_at)->toISOString(),
            ] : null,
            'character' => $character ? [
                'id' => $character->id,
                'name' => $character->name,
                'cover_url' => $character->cover_url,
                'avatar_url' => $character->avatar_url,
                'deleted_at' => optional($character->deleted_at)->toISOString(),
            ] : null,
        ];
    }
}
