<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BillingException;
use App\Events\ChatMessageCreated;
use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\ChatMessageResource;
use App\Http\Resources\Api\V1\ChatSessionResource;
use App\Models\ApiConnection;
use App\Models\AiBillingRecord;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\ChatModelCallLog;
use App\Models\ChatSession;
use App\Models\ModelPreset;
use App\Models\WorldBook;
use App\Services\PersonaService;
use App\Services\BillingService;
use App\Services\ChatModelCallLogger;
use App\Services\MvuService;
use App\Services\PromptAssemblyService;
use App\Services\TaskProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatController extends ApiController
{
    protected function query()
    {
        // 对话页只操作登录者自己的会话。管理员查看他人会话请走 admin/chats 管理接口，
        // 避免在普通对话页里用管理员的余额却把 token / 生图费用记到会话所有者账上。
        return $this->scopedQuery(ChatSession::class, true)
            ->where('user_id', $this->user()->id)
            ->with(['character'])
            ->orderByDesc('last_message_at');
    }

    /* ------------------------------------------------------------------ */
    /* 用户侧对话配置（模型 / 预设 / 世界书 / 我的人设）                  */
    /* ------------------------------------------------------------------ */

    /** GET /chat/options —— 供对话页设置面板与新建会话使用 */
    public function options(PersonaService $personas): JsonResponse
    {
        $user = $this->user();
        $connections = $this->availableChatConnections();

        $models = [];
        foreach ($connections as $connection) {
            $model = $connection->default_model ?: 'gpt-4o-mini';
            $models[] = [
                'value' => $model,
                'label' => $connection->name.' · '.$model,
                'connection_id' => $connection->id,
                'connection_name' => $connection->name,
                'provider' => $connection->provider,
            ];
        }
        $models = array_values(array_unique($models, SORT_REGULAR));

        $presets = $this->accessiblePresets()->map(fn (ModelPreset $preset) => [
            'id' => $preset->id,
            'name' => $preset->name,
            'description' => $preset->description,
            'is_default' => (bool) $preset->is_default,
            'is_public' => (bool) $preset->is_public,
            'api_connection_id' => $preset->api_connection_id,
            'max_output_tokens' => $this->presetMaxOutputTokens($preset),
        ])->values();

        [$minOutput, $maxOutput, $defaultOutput] = $this->outputTokenLimits();

        $books = $this->accessibleWorldBooks()->map(fn (WorldBook $book) => [
            'id' => $book->id,
            'name' => $book->name,
            'description' => $book->description,
            'is_public' => (bool) $book->is_public,
        ])->values();

        $prefs = is_array($user->preferences) ? $user->preferences : [];
        $personaState = $personas->state($prefs);
        $defaultPersona = $personaState['active'];

        return $this->success([
            'chat_configured' => $connections->isNotEmpty(),
            'connections' => $connections->map(fn (ApiConnection $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'provider' => $c->provider,
                'default_model' => $c->default_model ?: 'gpt-4o-mini',
            ])->values(),
            'models' => $models,
            'presets' => $presets,
            'world_books' => $books,
            'defaults' => [
                'model' => $models[0]['value'] ?? null,
                'temperature' => 0.8,
                'max_output_tokens' => $defaultOutput,
            ],
            'limits' => [
                'max_output_tokens' => [
                    'min' => $minOutput,
                    'max' => $maxOutput,
                ],
            ],
            'persona' => [
                'id' => $defaultPersona['id'] ?? null,
                'name' => (string) ($defaultPersona['name'] ?? ''),
                'description' => (string) ($defaultPersona['description'] ?? ''),
            ],
            'personas' => array_map(fn (array $item) => [
                'id' => $item['id'],
                'name' => $item['name'],
                'description' => $item['description'],
            ], $personaState['personas']),
            'active_persona_id' => $personaState['active_persona_id'],
        ]);
    }

    /** 当前用户可用的对话模型连接：平台全局 + 所属租户，仅启用状态 */
    protected function availableChatConnections()
    {
        $tenantId = $this->tenantId();

        return ApiConnection::query()
            ->with('apiProvider')
            ->where('model_type', ApiConnection::TYPE_CHAT)
            ->where('status', 'active')
            ->withActiveProvider()
            ->where(function ($query) use ($tenantId): void {
                $query->whereNull('tenant_id');
                if ($tenantId !== null) {
                    $query->orWhere('tenant_id', $tenantId);
                }
            })
            ->orderBy('priority')
            ->orderBy('id')
            ->get();
    }

    /** @return array<int, string> */
    protected function allowedChatModels(): array
    {
        return $this->availableChatConnections()
            ->map(fn (ApiConnection $c) => (string) ($c->default_model ?: 'gpt-4o-mini'))
            ->unique()
            ->values()
            ->all();
    }

    /** @return array{0: int, 1: int, 2: int} [最小值, 最大值, 默认值] */
    protected function outputTokenLimits(): array
    {
        $min = max(1, (int) config('billing.min_output_tokens', 1024));
        $max = max($min, (int) config('billing.max_output_tokens', 655355));
        $default = min($max, max($min, (int) config('billing.default_max_output_tokens', 4096)));

        return [$min, $max, $default];
    }

    protected function maxOutputTokenRules(bool $sometimes = false): string
    {
        [$min, $max] = $this->outputTokenLimits();

        return ($sometimes ? 'sometimes|' : '').'nullable|integer|min:'.$min.'|max:'.$max;
    }

    protected function presetMaxOutputTokens(ModelPreset $preset): ?int
    {
        $parameters = is_array($preset->parameters) ? $preset->parameters : [];
        $value = $parameters['openai_max_tokens'] ?? $parameters['max_tokens'] ?? null;

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    protected function accessiblePresets()
    {
        $user = $this->user();
        $query = ModelPreset::query()->where(function ($q) use ($user): void {
            $q->whereNull('tenant_id');
            if ($user?->tenant_id) {
                $q->orWhere('tenant_id', $user->tenant_id);
            }
        });
        if (! $user?->isAdmin()) {
            $query->where(function ($q) use ($user): void {
                $q->where('is_public', true)
                    ->orWhere('is_default', true)
                    ->orWhere('created_by', $user->id);
            });
        }

        return $query->orderByDesc('is_default')->orderBy('name')->get();
    }

    protected function accessibleWorldBooks()
    {
        $user = $this->user();
        $query = WorldBook::query()->where(function ($q) use ($user): void {
            $q->whereNull('tenant_id');
            if ($user?->tenant_id) {
                $q->orWhere('tenant_id', $user->tenant_id);
            }
        });
        if (! $user?->isAdmin()) {
            $query->where(function ($q) use ($user): void {
                $q->where('is_public', true)->orWhere('creator_id', $user->id);
            });
        }

        return $query->orderBy('name')->get();
    }

    protected function assertPresetAccessible(?int $id): ?ModelPreset
    {
        if (! $id) {
            return null;
        }
        $preset = ModelPreset::find($id);
        $user = $this->user();
        if (! $preset) {
            throw ValidationException::withMessages(['preset_id' => ['所选预设不存在']]);
        }
        $tenantOk = $user->isSuperAdmin()
            || $preset->tenant_id === null
            || (int) $preset->tenant_id === (int) $user->tenant_id;
        $allowed = $tenantOk && ($user->isAdmin()
            || $preset->is_public
            || $preset->is_default
            || (int) $preset->created_by === (int) $user->id);
        if (! $allowed) {
            throw ValidationException::withMessages(['preset_id' => ['无权使用该预设']]);
        }

        return $preset;
    }

    protected function assertConnectionAccessible(?int $id): ?ApiConnection
    {
        if (! $id) {
            return null;
        }
        $connection = ApiConnection::query()
            ->with('apiProvider')
            ->where('model_type', ApiConnection::TYPE_CHAT)
            ->where('status', 'active')
            ->withActiveProvider()
            ->find($id);
        $user = $this->user();
        if (! $connection) {
            throw ValidationException::withMessages(['api_connection_id' => ['所选模型连接不可用']]);
        }
        $tenantOk = $user->isSuperAdmin()
            || $connection->tenant_id === null
            || (int) $connection->tenant_id === (int) $user->tenant_id;
        if (! $tenantOk) {
            throw ValidationException::withMessages(['api_connection_id' => ['无权使用该模型连接']]);
        }

        return $connection;
    }

    /** @return array<int, int> */
    protected function assertWorldBooksAccessible(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($ids, 'is_numeric'))));
        if ($ids === []) {
            return [];
        }
        $user = $this->user();
        $books = WorldBook::query()->whereIn('id', $ids)->get();
        if ($books->count() !== count($ids)) {
            throw ValidationException::withMessages(['world_book_ids' => ['包含不存在的世界书']]);
        }
        foreach ($books as $book) {
            $tenantOk = $user->isSuperAdmin()
                || $book->tenant_id === null
                || (int) $book->tenant_id === (int) $user->tenant_id;
            $allowed = $tenantOk && ($user->isAdmin() || $book->is_public || (int) $book->creator_id === (int) $user->id);
            if (! $allowed) {
                throw ValidationException::withMessages(['world_book_ids' => ['包含无权使用的世界书']]);
            }
        }

        return $ids;
    }

    protected function assertModelAllowed(?string $model): ?string
    {
        if ($model === null || $model === '') {
            return null;
        }
        if (! in_array($model, $this->allowedChatModels(), true)) {
            throw ValidationException::withMessages(['model' => ['当前模型不可用，请重新选择模型或联系管理员配置对话模型连接']]);
        }

        return $model;
    }

    /**
     * 会话选择的人设必须是当前账号人设库中存在的条目（防止提交他人 ID 或已删除人设）。
     */
    protected function assertPersonaAllowed($user, $raw): ?string
    {
        $id = trim((string) ($raw ?? ''));
        if ($id === '') {
            return null;
        }
        $personas = app(PersonaService::class);
        $state = $personas->state(is_array($user?->preferences) ? $user->preferences : []);
        if (! $personas->find($state['personas'], $id)) {
            throw ValidationException::withMessages(['persona_id' => ['所选人设不存在或已被删除，请刷新后重试']]);
        }

        return $id;
    }

    protected function personaName($user, ?array $context = []): string
    {
        $persona = app(PersonaService::class)->forContext(
            is_array($user?->preferences) ? $user->preferences : [],
            $context ?? [],
        );
        $name = trim((string) ($persona['name'] ?? ''));

        return $name !== '' ? $name : (string) ($user?->profile?->display_name ?: $user?->name ?: '你');
    }

    /* ------------------------------------------------------------------ */
    /* 会话 CRUD / 设置                                                   */
    /* ------------------------------------------------------------------ */

    public function index(): JsonResponse
    {
        $perPage = min(max(request()->integer('per_page', 20), 1), 100);
        $items = $this->query()->paginate($perPage)->getCollection();

        return $this->success(ChatSessionResource::collection($items));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'character_id' => 'nullable|integer|exists:characters,id',
            'preset_id' => 'nullable|integer',
            'api_connection_id' => 'nullable|integer',
            'title' => 'nullable|string|max:191',
            'world_book_ids' => 'nullable|array',
            'world_book_ids.*' => 'integer',
            'context' => 'nullable|array',
            'temperature' => 'nullable|numeric|min:0|max:2',
            'max_output_tokens' => $this->maxOutputTokenRules(),
            'model' => 'nullable|string|max:128',
            'persona_id' => 'nullable|string|max:64',
        ]);

        $this->assertPresetAccessible(isset($data['preset_id']) ? (int) $data['preset_id'] : null);
        $this->assertConnectionAccessible(isset($data['api_connection_id']) ? (int) $data['api_connection_id'] : null);
        if (isset($data['world_book_ids'])) {
            $data['world_book_ids'] = $this->assertWorldBooksAccessible($data['world_book_ids']);
        }
        $this->assertModelAllowed($data['model'] ?? null);

        $user = $this->user();
        $character = ! empty($data['character_id']) ? Character::find($data['character_id']) : null;
        $context = is_array($data['context'] ?? null) ? $data['context'] : [];
        if (array_key_exists('temperature', $data) && $data['temperature'] !== null) {
            $context['temperature'] = (float) $data['temperature'];
        }
        if (array_key_exists('max_output_tokens', $data)) {
            if ($data['max_output_tokens'] === null) {
                unset($context['max_output_tokens']);
            } else {
                $context['max_output_tokens'] = (int) $data['max_output_tokens'];
            }
        }
        if (! empty($data['model'])) {
            $context['model'] = $data['model'];
        }
        // 会话人设：可新建时直接指定；未指定则使用账号默认人设（由 PromptAssemblyService 解析）
        if (array_key_exists('persona_id', $data)) {
            $personaId = $this->assertPersonaAllowed($user, $data['persona_id']);
            if ($personaId === null) {
                unset($context['persona_id']);
            } else {
                $context['persona_id'] = $personaId;
            }
        } elseif (array_key_exists('persona_id', $context)) {
            $personaId = $this->assertPersonaAllowed($user, $context['persona_id']);
            if ($personaId === null) {
                unset($context['persona_id']);
            } else {
                $context['persona_id'] = $personaId;
            }
        }
        $data['user_id'] = $user->id;
        $data['tenant_id'] = $this->tenantId();
        $data['context'] = $context;
        if (empty($data['title'])) {
            $data['title'] = $character?->name ?: '新对话';
        }
        unset($data['temperature'], $data['max_output_tokens'], $data['model'], $data['persona_id']);

        $session = ChatSession::create($data);
        $session->load('character');
        $this->seedGreeting($session, $user);
        $this->broadcastSession('create', $session);

        return $this->success(new ChatSessionResource($session->fresh(['character'])), '会话已创建', 201);
    }

    public function show(int $id): JsonResponse
    {
        $session = $this->query()->findOrFail($id);

        return $this->success(new ChatSessionResource($session));
    }

    /** PATCH /chats/{chat} —— 保存对话设置：模型连接 / 预设 / 温度 / 模型 / 世界书 / 当前人设 */
    public function updateSettings(int $id, Request $request): JsonResponse
    {
        $session = $this->query()->findOrFail($id);
        $data = $request->validate([
            'title' => 'sometimes|nullable|string|max:191',
            'preset_id' => 'sometimes|nullable|integer',
            'api_connection_id' => 'sometimes|nullable|integer',
            'world_book_ids' => 'sometimes|nullable|array',
            'world_book_ids.*' => 'integer',
            'context' => 'sometimes|nullable|array',
            'temperature' => 'sometimes|nullable|numeric|min:0|max:2',
            'max_output_tokens' => $this->maxOutputTokenRules(true),
            'model' => 'sometimes|nullable|string|max:128',
            'persona_id' => 'sometimes|nullable|string|max:64',
        ]);

        $updates = [];
        if (array_key_exists('title', $data)) {
            $updates['title'] = $data['title'] ?: ($session->character?->name ?: '新对话');
        }
        if (array_key_exists('preset_id', $data)) {
            $this->assertPresetAccessible($data['preset_id'] ? (int) $data['preset_id'] : null);
            $updates['preset_id'] = $data['preset_id'] ?: null;
        }
        if (array_key_exists('api_connection_id', $data)) {
            $this->assertConnectionAccessible($data['api_connection_id'] ? (int) $data['api_connection_id'] : null);
            $updates['api_connection_id'] = $data['api_connection_id'] ?: null;
        }
        if (array_key_exists('world_book_ids', $data)) {
            $updates['world_book_ids'] = $this->assertWorldBooksAccessible($data['world_book_ids'] ?? []);
        }

        $context = is_array($session->context) ? $session->context : [];
        if (array_key_exists('context', $data) && is_array($data['context'])) {
            $context = array_merge($context, $data['context']);
        }
        if (array_key_exists('temperature', $data)) {
            if ($data['temperature'] === null) {
                unset($context['temperature']);
            } else {
                $context['temperature'] = (float) $data['temperature'];
            }
        }
        if (array_key_exists('max_output_tokens', $data)) {
            if ($data['max_output_tokens'] === null) {
                unset($context['max_output_tokens']);
            } else {
                $context['max_output_tokens'] = (int) $data['max_output_tokens'];
            }
        }
        if (array_key_exists('model', $data)) {
            $model = $this->assertModelAllowed($data['model'] ?: null);
            if ($model === null) {
                unset($context['model']);
            } else {
                $context['model'] = $model;
            }
        }
        if (array_key_exists('persona_id', $data)) {
            $personaId = $this->assertPersonaAllowed($this->user(), $data['persona_id']);
            if ($personaId === null) {
                unset($context['persona_id']);
            } else {
                $context['persona_id'] = $personaId;
            }
        } elseif (array_key_exists('context', $data) && is_array($data['context']) && array_key_exists('persona_id', $data['context'])) {
            $personaId = $this->assertPersonaAllowed($this->user(), $context['persona_id'] ?? null);
            if ($personaId === null) {
                unset($context['persona_id']);
            } else {
                $context['persona_id'] = $personaId;
            }
        }
        $updates['context'] = $context;
        $session->update($updates);

        return $this->success(new ChatSessionResource($session->fresh(['character'])), '对话设置已保存');
    }

    /** DELETE /chats/{chat} —— 删除（归档）自己的会话 */
    public function destroy(int $id): JsonResponse
    {
        $session = $this->query()->findOrFail($id);
        $session->delete();
        $this->broadcastSession('delete', $session);

        return $this->success(null, '会话已删除');
    }

    /** GET /chats/{chat}/messages —— 取最近 N 条并按时间正序返回 */
    public function messages(int $id): JsonResponse
    {
        $session = $this->query()->findOrFail($id);
        $limit = min(max(request()->integer('per_page', 50), 1), 200);
        $query = $session->messages()->with('creations')->orderByDesc('id');
        if (request()->filled('before_id')) {
            $query->where('id', '<', request()->integer('before_id'));
        }
        $messages = $query->limit($limit)->get()->reverse()->values();
        $decorated = app(MvuService::class)->decorateMessages($session, $messages);
        $payload = ChatMessageResource::collection($messages)->resolve(request());
        foreach ($payload as &$item) {
            $id = (int) ($item['id'] ?? 0);
            if (isset($decorated[$id])) {
                $item['content'] = $decorated[$id]['body'];
                $item['mvu'] = $decorated[$id]['mvu'];
            }
        }
        unset($item);

        return $this->success($payload);
    }

    /** 新会话首条消息：角色开场白（first_mes）落库并做基础变量替换 */
    protected function seedGreeting(ChatSession $session, $user): void
    {
        $character = $session->character;
        if (! $character) {
            return;
        }
        $greeting = trim((string) $character->first_mes);
        if ($greeting === '') {
            return;
        }
        $personaName = $this->personaName($user, is_array($session->context) ? $session->context : []);
        $greeting = str_replace(
            ['{{char}}', '{{charIfNotGroup}}', '{{charName}}', '{{user}}', '{{userName}}', '{{personaName}}'],
            [$character->name, $character->name, $character->name, $personaName, $personaName, $personaName],
            $greeting,
        );
        $mvuService = app(MvuService::class);
        $prepared = $mvuService->prepareAssistantReply($session, $greeting);
        $meta = ['greeting' => true];
        if (is_array($prepared['meta'])) {
            $meta['mvu'] = $prepared['meta'];
        }
        $message = ChatMessage::create([
            'session_id' => $session->id,
            'user_id' => $user->id,
            'role' => 'assistant',
            'content' => $prepared['body'],
            'status' => 'completed',
            'meta' => $meta,
        ]);
        $session->forceFill([
            'message_count' => 1,
            'last_message_at' => now(),
        ])->save();
        $this->broadcastMessage($session, $message);
    }

    /* ------------------------------------------------------------------ */
    /* 消息发送 / 重新生成 / 撤回                                         */
    /* ------------------------------------------------------------------ */

    protected function stopKey(ChatSession $session): string
    {
        return 'chat:stop:'.$session->id;
    }

    protected function resolvePreset(ChatSession $session): ?ModelPreset
    {
        if ($session->preset_id) {
            $preset = ModelPreset::find($session->preset_id);
            if ($preset) {
                return $preset;
            }
        }
        $character = $session->character;
        if ($character && $character->default_preset_id) {
            $preset = ModelPreset::find($character->default_preset_id);
            if ($preset) {
                return $preset;
            }
        }
        $tenantId = $this->tenantId();

        return ModelPreset::query()
            ->where(function ($q) use ($tenantId): void {
                $q->whereNull('tenant_id');
                if ($tenantId !== null) {
                    $q->orWhere('tenant_id', $tenantId);
                }
            })
            ->where('is_default', true)
            ->orderBy('id')
            ->first();
    }

    /** 合并：请求覆盖 > 会话 context > 预设 parameters > 默认值 */
    protected function generationOptions(ChatSession $session, array $data, ApiConnection $connection): array
    {
        $preset = $this->resolvePreset($session);
        $parameters = is_array($preset?->parameters) ? $preset->parameters : [];
        $context = is_array($session->context) ? $session->context : [];

        $temperature = array_key_exists('temperature', $data) && $data['temperature'] !== null
            ? (float) $data['temperature']
            : (isset($context['temperature']) ? (float) $context['temperature'] : (isset($parameters['temperature']) ? (float) $parameters['temperature'] : 0.8));
        $temperature = max(0.0, min(2.0, $temperature));

        $allowed = $this->allowedChatModels();
        $model = $data['model'] ?? ($context['model'] ?? ($connection->default_model ?: 'gpt-4o-mini'));
        if (! in_array($model, $allowed, true)) {
            $model = $connection->default_model ?: ($allowed[0] ?? 'gpt-4o-mini');
        }

        [$minOutput, $maxOutput, $defaultOutput] = $this->outputTokenLimits();
        $requestMaxOutput = $data['max_output_tokens'] ?? null;
        $contextMaxOutput = $context['max_output_tokens'] ?? null;
        $presetMaxOutput = $parameters['openai_max_tokens'] ?? $parameters['max_tokens'] ?? null;
        if (is_numeric($requestMaxOutput) && (int) $requestMaxOutput > 0) {
            $maxOutputTokens = max($minOutput, min($maxOutput, (int) $requestMaxOutput));
        } elseif (is_numeric($contextMaxOutput) && (int) $contextMaxOutput > 0) {
            $maxOutputTokens = max($minOutput, min($maxOutput, (int) $contextMaxOutput));
        } elseif (is_numeric($presetMaxOutput) && (int) $presetMaxOutput > 0) {
            $maxOutputTokens = min($maxOutput, (int) $presetMaxOutput);
        } else {
            $maxOutputTokens = $defaultOutput;
        }

        return [
            'preset' => $preset,
            'parameters' => $parameters,
            'context' => $context,
            'temperature' => $temperature,
            'model' => $model,
            'max_output_tokens' => $maxOutputTokens,
        ];
    }

    protected function upstreamPayload(ChatSession $session, array $options): array
    {
        $parameters = $options['parameters'];
        $payload = [
            'model' => $options['model'],
            'messages' => app(PromptAssemblyService::class)->build($session),
            'temperature' => $options['temperature'],
            'stream' => true,
            // OpenAI 兼容流式接口：要求最后额外返回 usage 块，用于按真实 token 结算。
            'stream_options' => ['include_usage' => true],
        ];
        foreach (['top_p', 'frequency_penalty', 'presence_penalty'] as $field) {
            if (isset($parameters[$field]) && is_numeric($parameters[$field])) {
                $payload[$field] = (float) $parameters[$field];
            }
        }
        $maxLimit = max(1, (int) config('billing.max_output_tokens', 655355));
        $maxTokens = $options['max_output_tokens']
            ?? ($parameters['openai_max_tokens'] ?? $parameters['max_tokens'] ?? null);
        if (! is_numeric($maxTokens) || (int) $maxTokens <= 0) {
            $maxTokens = config('billing.default_max_output_tokens', 4096);
        }
        $payload['max_tokens'] = min((int) $maxTokens, $maxLimit);

        return $payload;
    }

    protected function persistGenerationContext(ChatSession $session, array $options): void
    {
        $context = is_array($session->context) ? $session->context : [];
        $context['temperature'] = $options['temperature'];
        $context['model'] = $options['model'];
        $session->forceFill(['context' => $context])->save();
    }

    protected function errorStream(string $message): StreamedResponse
    {
        return response()->stream(function () use ($message): void {
            $this->sse(['type' => 'error', 'message' => $message]);
        }, 200, $this->sseHeaders());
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
            'temperature' => 'nullable|numeric|min:0|max:2',
            'max_output_tokens' => $this->maxOutputTokenRules(),
        ]);
        $this->assertModelAllowed($data['model'] ?? null);

        $connection = $this->resolveConnection($session);
        if (! $connection || ! $connection->base_url) {
            return $this->errorStream('未配置可用的模型 API 连接，请联系管理员在模型管理中添加并启用对话模型');
        }

        $userMessage = ChatMessage::create([
            'session_id' => $session->id,
            'user_id' => $this->user()->id,
            'role' => 'user',
            'content' => $data['content'],
            'status' => 'completed',
        ]);
        $this->broadcastMessage($session, $userMessage);

        $session->forceFill([
            'message_count' => $session->messages()->count(),
            'last_message_at' => now(),
        ])->save();

        $options = $this->generationOptions($session, $data, $connection);
        $this->persistGenerationContext($session, $options);
        $payload = $this->upstreamPayload($session, $options);
        Cache::forget($this->stopKey($session));

        try {
            $billing = app(BillingService::class)->holdTokenUsage(
                $this->user(),
                (string) $payload['model'],
                'chat',
                $payload['messages'],
                (int) $payload['max_tokens'],
                'chat:send:'.$userMessage->id,
                'chat',
                [
                    'provider' => $connection->provider,
                    'api_connection_id' => $connection->id,
                    'chat_session_id' => $session->id,
                    'chat_message_id' => $userMessage->id,
                ],
            );
        } catch (BillingException $e) {
            $userMessage->delete();
            $latest = $session->messages()->orderByDesc('id')->first();
            $session->forceFill([
                'message_count' => $session->messages()->count(),
                'last_message_at' => $latest?->created_at,
            ])->save();

            return $this->errorStream($e->getMessage());
        }

        // 真实动作推进任务：每发一条消息，chat_count 类任务进度 +1（达到目标 → 可领取）
        app(TaskProgressService::class)->bump($this->user(), 'chat_count', 1);

        // 对话调试器：记录真正发给上游的最终请求体（仅超级管理员可查看）。
        $callLog = app(ChatModelCallLogger::class)->start(
            $session,
            $connection,
            $payload,
            'send',
            $userMessage->id,
            $options['preset'] ?? null,
        );

        return response()->stream(function () use ($session, $connection, $payload, $billing, $callLog): void {
            $this->relayUpstream($session, $connection, $payload, $billing, $callLog);
        }, 200, $this->sseHeaders());
    }

    protected function resolveConnection(ChatSession $session): ?ApiConnection
    {
        if ($session->api_connection_id) {
            $connection = $session->connection;
            $tenantId = $this->tenantId();
            if ($connection
                && $connection->apiProvider?->status === 'active'
                && $connection->model_type === ApiConnection::TYPE_CHAT
                && $connection->status === 'active'
                && ($connection->tenant_id === null || $this->user()?->isSuperAdmin() || (int) $connection->tenant_id === (int) $tenantId)) {
                return $connection;
            }
        }

        return $this->availableChatConnections()->first();
    }

    /**
     * 重新生成最后一轮助手回复：保留最后一条用户消息，删除其后的助手消息并重新请求上游。
     */
    public function regenerate(int $id, Request $request): StreamedResponse|JsonResponse
    {
        $session = $this->query()->findOrFail($id);
        $data = $request->validate([
            'model' => 'nullable|string|max:64',
            'temperature' => 'nullable|numeric|min:0|max:2',
            'max_output_tokens' => $this->maxOutputTokenRules(),
        ]);
        $this->assertModelAllowed($data['model'] ?? null);

        $lastUser = $session->messages()->where('role', 'user')->orderByDesc('id')->first();
        if (! $lastUser) {
            return $this->fail('还没有可重新生成的用户消息', 422);
        }
        $connection = $this->resolveConnection($session);
        if (! $connection || ! $connection->base_url) {
            return $this->fail('未配置可用的模型 API 连接，无法重新生成', 503);
        }

        $session->messages()->where('role', 'assistant')->where('id', '>', $lastUser->id)->delete();
        $session->forceFill([
            'message_count' => $session->messages()->count(),
        ])->save();

        $options = $this->generationOptions($session, $data, $connection);
        $this->persistGenerationContext($session, $options);
        $payload = $this->upstreamPayload($session->fresh(['character', 'preset']), $options);
        Cache::forget($this->stopKey($session));

        try {
            $billing = app(BillingService::class)->holdTokenUsage(
                $this->user(),
                (string) $payload['model'],
                'chat',
                $payload['messages'],
                (int) $payload['max_tokens'],
                'chat:regen:'.Str::uuid()->toString(),
                'regenerate',
                [
                    'provider' => $connection->provider,
                    'api_connection_id' => $connection->id,
                    'chat_session_id' => $session->id,
                ],
            );
        } catch (BillingException $e) {
            return $this->errorStream($e->getMessage());
        }

        $callLog = app(ChatModelCallLogger::class)->start(
            $session,
            $connection,
            $payload,
            'regenerate',
            $lastUser->id,
            $options['preset'] ?? null,
        );

        return response()->stream(function () use ($session, $connection, $payload, $billing, $callLog): void {
            $this->relayUpstream($session, $connection, $payload, $billing, $callLog);
        }, 200, $this->sseHeaders());
    }

    /**
     * 撤回最后一轮：删除最后一条用户消息及其后的助手回复，返回被撤回的用户输入。
     */
    public function withdrawLast(int $id): JsonResponse
    {
        $session = $this->query()->findOrFail($id);
        $lastUser = $session->messages()->where('role', 'user')->orderByDesc('id')->first();
        if (! $lastUser) {
            return $this->fail('当前没有可撤回的对话', 422);
        }

        $deleted = DB::transaction(function () use ($session, $lastUser): int {
            $count = $session->messages()
                ->whereIn('role', ['user', 'assistant'])
                ->where('id', '>=', $lastUser->id)
                ->delete();
            $latest = $session->messages()->orderByDesc('id')->first();
            $session->forceFill([
                'message_count' => $session->messages()->count(),
                'last_message_at' => $latest?->created_at ?? null,
            ])->save();

            return $count;
        });
        return $this->success([
            'user_content' => $lastUser->content,
            'deleted' => $deleted,
            'message_count' => $session->fresh()->message_count,
        ], '已撤回最后一轮');
    }

    public function stop(int $id): JsonResponse
    {
        $session = $this->query()->findOrFail($id);
        Cache::put($this->stopKey($session), true, now()->addMinutes(3));
        $session->messages()->where('status', 'pending')->update(['status' => 'stopped']);

        return $this->success(null, '已请求停止生成');
    }

    /**
     * 读取上游 OpenAI 兼容的 SSE（MiniMax /v1/chat/completions），逐 delta 转发；
     * 只透传 content 与阶段状态：reasoning_content 仅累计后落到数据库列，
     * 不向前端发送推理正文，只在等待响应 / 模型开始思考时发送 thinking 状态事件。
     */
    protected function relayUpstream(
        ChatSession $session,
        ApiConnection $connection,
        array $payload,
        ?AiBillingRecord $billing = null,
        ?ChatModelCallLog $callLog = null,
    ): void
    {
        $startedAt = microtime(true);
        $timeoutSeconds = max(1, (int) config('billing.chat_timeout_seconds', 180));
        $deadline = $startedAt + $timeoutSeconds;
        $timedOut = false;
        $body = null;
        $content = '';
        $reasoning = '';
        $usage = null;
        $billingService = app(BillingService::class);
        $thinkingReasoningSent = false;
        $finishReason = null;
        $error = null;
        $cancelled = false;
        $stopKey = $this->stopKey($session);
        $url = rtrim($connection->base_url, '/').'/chat/completions';

        // 立即告知客户端已收到请求、正在等待模型；即使上游首字前长时间思考也能刷新状态。
        $this->sse(['type' => 'thinking', 'phase' => 'waiting', 'message' => 'AI 正在思考中…']);

        try {
            $response = Http::withToken((string) $connection->api_key_encrypted)
                ->accept('text/event-stream')
                ->timeout($timeoutSeconds)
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
                    if (Cache::has($stopKey)) {
                        $cancelled = true;
                        break;
                    }
                    if (microtime(true) >= $deadline) {
                        $timedOut = true;
                        break;
                    }
                    try {
                        $chunk = $body->read(4096);
                    } catch (\Throwable $readError) {
                        if (microtime(true) >= $deadline - 0.5 || preg_match('/cURL error 28|timed out|timeout/i', $readError->getMessage())) {
                            $timedOut = true;
                        } else {
                            $error = substr($readError->getMessage(), 0, 300);
                        }
                        break;
                    }
                    if (microtime(true) >= $deadline) {
                        $timedOut = true;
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
                        if (Cache::has($stopKey)) {
                            $cancelled = true;
                            break;
                        }
                        if (microtime(true) >= $deadline) {
                            $timedOut = true;
                            break;
                        }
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
                        if (isset($json['usage']) && is_array($json['usage'])) {
                            $parsedUsage = $billingService->normalizeUpstreamUsage($json['usage']);
                            if (($parsedUsage['input_tokens'] + $parsedUsage['output_tokens']) > 0) {
                                $usage = $parsedUsage;
                            }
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
                        if (! $thinkingReasoningSent && trim($reasoning) !== '') {
                            // 思考模式：只发阶段标记，不暴露推理内容
                            $thinkingReasoningSent = true;
                            $this->sse(['type' => 'thinking', 'phase' => 'reasoning', 'message' => 'AI 正在思考中…']);
                        }
                        if (! empty($choice['finish_reason'])) {
                            $finishReason = (string) $choice['finish_reason'];
                        }
                    }
                    if ($cancelled || $timedOut) {
                        break;
                    }
                }

                if (! $metaSent && $error === null && ! $cancelled && ! $timedOut) {
                    $this->sse(['type' => 'meta', 'model' => $payload['model']]);
                }
            }
        } catch (\Throwable $e) {
            if (microtime(true) >= $deadline - 0.5 || preg_match('/cURL error 28|timed out|timeout/i', $e->getMessage())) {
                $timedOut = true;
            } else {
                $error = $error ?? substr($e->getMessage(), 0, 500);
            }
        }

        if ($timedOut) {
            $error = '模型请求超过 '.$timeoutSeconds.' 秒仍未完成，已中断（按输入 token + '.$billingService->timeoutPenaltyPoints().' 积分计费）';
            if (is_object($body)) {
                try {
                    $body->close();
                } catch (\Throwable $ignored) {
                }
            }
        }

        // 思考模型可能在输出额度耗尽时只返回 reasoning_content、没有正文；
        // 这种情况不能当作成功回复落库，否则前端只会渲染出一个空白气泡。
        if ($error === null && ! $cancelled && trim($content) === '') {
            $outputLimit = (int) ($payload['max_tokens'] ?? 0);
            if (trim($reasoning) !== '') {
                $error = $finishReason === 'length'
                    ? '模型在思考阶段用完了输出额度（当前上限 '.$outputLimit.' tokens），没有生成正文。请重试、更换模型，或联系管理员调高最大输出 tokens。'
                    : '模型只返回了思考过程，没有生成正文。请重新生成或更换模型。';
            } else {
                $error = '模型没有返回正文内容。请重新生成或更换模型。';
            }
        }

        $latency = (int) round((microtime(true) - $startedAt) * 1000);

        if ($error !== null && trim($content) === '' && ! $cancelled) {
            $failed = ChatMessage::create([
                'session_id' => $session->id,
                'role' => 'assistant',
                'content' => '',
                'status' => 'failed',
                'error' => $error,
                'model' => $payload['model'],
                'provider' => $connection->provider,
                'latency_ms' => $latency,
            ]);
            $this->updateSessionAfterReply($session);
            Cache::forget($stopKey);
            $timedBilling = null;
            if ($timedOut && $billing) {
                try {
                    $timedBilling = $this->settleTimedOutBilling($billing, $billingService, $payload, $usage, $content, $reasoning, (string) $error);
                    if ($timedBilling->status === 'settled') {
                        $failed->forceFill([
                            'tokens' => (int) $timedBilling->total_tokens,
                            'cost' => (float) $timedBilling->revenue_usd,
                        ])->save();
                        $this->addSessionBillingTotals($session, $timedBilling);
                    }
                } catch (\Throwable $billingError) {
                    Log::error('AI chat timeout billing settle failed: '.$billingError->getMessage(), ['billing_id' => $billing->id]);
                    $this->releaseBillingHold($billing, '超时计费结算失败: '.$billingError->getMessage(), 'failed');
                }
            } else {
                $this->releaseBillingHold($billing, $error ?: '上游未返回内容', 'failed');
            }
            $this->finishModelCallLog(
                $callLog,
                'failed',
                $latency,
                $timedBilling,
                $failed->id,
                $finishReason,
                (string) $error,
                $content,
                $reasoning,
            );
            $this->sse(['type' => 'error', 'message' => $error, 'message_id' => $failed->id, 'timed_out' => $timedOut, 'billing' => $this->billingPayload($timedBilling)]);

            return;
        }

        if ($cancelled && trim($content) === '') {
            $this->updateSessionAfterReply($session);
            Cache::forget($stopKey);
            $this->releaseBillingHold($billing, '用户取消生成，未产生输出', 'released');
            $this->finishModelCallLog(
                $callLog,
                'stopped',
                $latency,
                null,
                null,
                $finishReason,
                null,
                $content,
                $reasoning,
            );
            $this->sse(['type' => 'done', 'message_id' => null, 'finish_reason' => $finishReason, 'stopped' => true]);

            return;
        }

        $mvuService = app(MvuService::class);
        $prepared = $mvuService->prepareAssistantReply($session, $content);
        $assistant = ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => $prepared['body'],
            'reasoning_content' => $reasoning !== '' ? $reasoning : null,
            'status' => ($error === null && ! $cancelled) ? 'completed' : 'stopped',
            'error' => $error,
            'model' => $payload['model'],
            'provider' => $connection->provider,
            'latency_ms' => $latency,
            'meta' => is_array($prepared['meta']) ? ['mvu' => $prepared['meta']] : null,
        ]);
        $billedRecord = null;
        if ($billing) {
            try {
                if ($timedOut) {
                    $billedRecord = $this->settleTimedOutBilling($billing, $billingService, $payload, $usage, $content, $reasoning, (string) $error);
                } else {
                    $usageSource = 'upstream';
                    if (! $usage) {
                        $usage = [
                            'input_tokens' => $billingService->estimateMessagesTokens($payload['messages'] ?? []),
                            'cached_input_tokens' => 0,
                            'cache_write_tokens' => 0,
                            'output_tokens' => $billingService->estimateTextTokens($content.($reasoning !== '' ? "\n".$reasoning : '')),
                            'reasoning_tokens' => 0,
                        ];
                        $usageSource = 'estimated';
                    }
                    $billedRecord = $billingService->settleToken($billing->id, $usage + ['usage_source' => $usageSource]);
                }
                if ($billedRecord->status === 'settled') {
                    $assistant->forceFill([
                        'tokens' => (int) $billedRecord->total_tokens,
                        'cost' => (float) $billedRecord->revenue_usd,
                    ])->save();
                }
            } catch (\Throwable $billingError) {
                Log::error('AI chat billing settle failed: '.$billingError->getMessage(), ['billing_id' => $billing->id]);
                $this->releaseBillingHold($billing, '计费结算失败: '.$billingError->getMessage(), 'failed');
            }
        }
        $this->updateSessionAfterReply($session);
        $this->addSessionBillingTotals($session, $billedRecord);
        $this->broadcastMessage($session, $assistant);
        Cache::forget($stopKey);
        $this->finishModelCallLog(
            $callLog,
            $cancelled ? 'stopped' : ($error !== null ? 'failed' : 'completed'),
            $latency,
            $billedRecord,
            $assistant->id,
            $finishReason,
            $error,
            $content,
            $reasoning,
        );

        if ($error !== null) {
            $this->sse([
                'type' => 'error',
                'message' => $error,
                'message_id' => $assistant->id,
                'stopped' => true,
                'timed_out' => $timedOut,
                'billing' => $this->billingPayload($billedRecord),
            ]);

            return;
        }

        $this->sse([
            'type' => 'done',
            'message_id' => $assistant->id,
            'finish_reason' => $finishReason,
            'stopped' => $cancelled,
            'timed_out' => $timedOut,
            'billing' => $this->billingPayload($billedRecord),
        ]);
    }

    protected function settleTimedOutBilling(
        AiBillingRecord $billing,
        BillingService $billingService,
        array $payload,
        ?array $usage,
        string $content,
        string $reasoning,
        string $error,
    ): AiBillingRecord {
        $inputTokens = $usage['input_tokens'] ?? $billingService->estimateMessagesTokens($payload['messages'] ?? []);
        $cachedInput = $usage['cached_input_tokens'] ?? 0;
        $cacheWrite = $usage['cache_write_tokens'] ?? 0;
        $outputTokens = $usage['output_tokens'] ?? $billingService->estimateTextTokens($content.($reasoning !== '' ? "\n".$reasoning : ''));
        $reasoningTokens = $usage['reasoning_tokens'] ?? 0;

        return $billingService->settleTimeout($billing->id, [
            'input_tokens' => (int) $inputTokens,
            'cached_input_tokens' => (int) $cachedInput,
            'cache_write_tokens' => (int) $cacheWrite,
            'output_tokens' => (int) $outputTokens,
            'reasoning_tokens' => (int) $reasoningTokens,
        ], $error);
    }

    protected function addSessionBillingTotals(ChatSession $session, ?AiBillingRecord $record): void
    {
        if (! $record || $record->status !== 'settled') {
            return;
        }
        $freshSession = ChatSession::find($session->id);
        if (! $freshSession) {
            return;
        }
        $freshSession->forceFill([
            'total_tokens' => (int) $freshSession->total_tokens + (int) $record->total_tokens,
            'total_cost' => (float) $freshSession->total_cost + (float) $record->revenue_usd,
        ])->save();
    }

    /**
     * 补齐对话调试记录的结果摘要；不影响已经返回给用户的流式结果。
     */
    protected function finishModelCallLog(
        ?ChatModelCallLog $callLog,
        string $status,
        int $latency,
        ?AiBillingRecord $record,
        ?int $assistantMessageId,
        ?string $finishReason,
        ?string $error,
        string $content,
        string $reasoning,
    ): void {
        if (! $callLog) {
            return;
        }

        $settled = $record && $record->status === 'settled';
        app(ChatModelCallLogger::class)->finish($callLog, [
            'status' => $status,
            'assistant_message_id' => $assistantMessageId,
            'latency_ms' => $latency,
            'total_tokens' => $record ? (int) $record->total_tokens : 0,
            'cost' => $settled ? (float) $record->revenue_usd : null,
            'finish_reason' => $finishReason,
            'output_chars' => mb_strlen($content),
            'reasoning_chars' => mb_strlen($reasoning),
            'response_content' => $content !== '' ? $content : null,
            'response_reasoning' => $reasoning !== '' ? $reasoning : null,
            'error_message' => $error !== null && $error !== '' ? $error : null,
            'finished_at' => now(),
        ]);
    }

    protected function releaseBillingHold(?AiBillingRecord $billing, string $error, string $status = 'failed'): void
    {
        if (! $billing) {
            return;
        }
        try {
            app(BillingService::class)->release($billing->id, $error, $status);
        } catch (\Throwable $e) {
            Log::warning('AI billing hold release failed: '.$e->getMessage(), ['billing_id' => $billing->id]);
        }
    }

    protected function billingPayload(?AiBillingRecord $record): ?array
    {
        if (! $record || $record->status !== 'settled') {
            return null;
        }

        return [
            'points' => (int) $record->rounded_points,
            'coins' => (int) $record->charged_coins,
            'diamonds' => (int) $record->charged_diamonds,
            'tokens' => (int) $record->total_tokens,
            'usage_source' => $record->usage_source,
        ];
    }

    protected function updateSessionAfterReply(ChatSession $session): void
    {
        $fresh = ChatSession::find($session->id);
        if (! $fresh) {
            return;
        }
        $fresh->forceFill([
            'message_count' => $fresh->messages()->count(),
            'last_message_at' => now(),
        ])->save();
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
