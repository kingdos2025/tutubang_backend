<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\CharacterResource;
use App\Models\Character;
use App\Models\Tag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CharacterController extends CrudController
{
    protected string $model = Character::class;

    protected string $resource = CharacterResource::class;

    protected array $with = ['tags', 'creator'];

    protected array $filters = ['status', 'visibility', 'creator_id'];

    protected array $searchable = ['name', 'description', 'personality'];

    protected ?string $creatorColumn = 'creator_id';

    public function __construct()
    {
        $rules = [
            'name' => 'required|string|max:191',
            'slug' => 'nullable|string|max:191',
            'description' => 'nullable|string',
            'creator_notes' => 'nullable|string',
            'personality' => 'nullable|string',
            'scenario' => 'nullable|string',
            'first_mes' => 'nullable|string',
            'mes_example' => 'nullable|string',
            'system_prompt' => 'nullable|string',
            'post_history_instructions' => 'nullable|string',
            'alternate_greetings' => 'nullable|array',
            'tags_raw' => 'nullable|array',
            'sprites' => 'nullable|array',
            'avatar_url' => 'nullable|string|max:512',
            'cover_url' => 'nullable|string|max:512',
            'character_version' => 'nullable|string|max:64',
            'source' => 'nullable|in:import,created,system',
            'visibility' => 'nullable|in:private,unlisted,public',
            'status' => 'nullable|in:draft,published,archived',
            'nsfw' => 'nullable|boolean',
            'lead' => 'nullable|in:female,male,other',
            'language' => 'nullable|string|max:32',
            'default_preset_id' => 'nullable|integer',
            'default_world_book_id' => 'nullable|integer',
            'tag_ids' => 'nullable|array',
            'tag_ids.*' => 'integer|exists:tags,id',
        ];

        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(fn (string $rule): string => 'sometimes|'.$rule)->all();
    }

    protected function authorizeWrite(): void
    {
        $user = $this->user();
        if (! $user || ! $user->isCreator()) {
            abort(403, '需要创作者权限');
        }
    }

    protected function validated(string $action): array
    {
        $data = parent::validated($action);
        unset($data['tag_ids']);

        return $data;
    }

    protected function afterWrite(string $action, $model): void
    {
        if (request()->filled('tag_ids')) {
            $model->tags()->sync(request()->input('tag_ids', []));
        }

        event(new ResourceChanged(
            resource: 'characters',
            action: $action,
            payload: ['id' => $model->id, 'name' => $model->name, 'status' => $model->status],
            tenantId: $model->tenant_id ? (int) $model->tenant_id : null,
            userId: $this->user()?->id,
        ));
    }

    public function publish(int $id): JsonResponse
    {
        $this->authorizeWrite();
        $character = $this->query()->findOrFail($id);
        $character->update([
            'status' => 'published',
            'visibility' => 'public',
            'published_at' => $character->published_at ?? now(),
        ]);
        $this->afterWrite('publish', $character);
        $this->audit('character.publish', 'character', $character->id, ['name' => $character->name]);

        return $this->success(new CharacterResource($character->fresh()), '发布成功');
    }

    public function import(Request $request): JsonResponse
    {
        $this->authorizeWrite();
        $data = $request->validate([
            'content' => 'required_without:file|string',
            'file' => 'nullable|file|max:10240',
            'name' => 'nullable|string|max:191',
        ]);

        $raw = $data['content'] ?? file_get_contents($request->file('file')->getRealPath());
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return $this->fail('无法解析角色卡 JSON', 422);
        }
        $card = $decoded['data'] ?? $decoded;

        $character = Character::create([
            'tenant_id' => $this->tenantId(),
            'creator_id' => $this->user()?->id,
            'name' => $data['name'] ?? $card['name'] ?? '未命名角色',
            'description' => $card['description'] ?? null,
            'creator_notes' => $card['creator_notes'] ?? null,
            'personality' => $card['personality'] ?? null,
            'scenario' => $card['scenario'] ?? null,
            'first_mes' => $card['first_mes'] ?? null,
            'mes_example' => $card['mes_example'] ?? null,
            'system_prompt' => $card['system_prompt'] ?? null,
            'post_history_instructions' => $card['post_history_instructions'] ?? null,
            'alternate_greetings' => $card['alternate_greetings'] ?? null,
            'tags_raw' => $card['tags'] ?? null,
            'character_version' => $card['character_version'] ?? null,
            'spec' => $decoded['spec'] ?? 'chara_card_v3',
            'spec_version' => $decoded['spec_version'] ?? '3.0',
            'source' => 'import',
        ]);

        $this->afterWrite('import', $character);

        return $this->success(new CharacterResource($character), '导入成功', 201);
    }

    public function tags(): JsonResponse
    {
        return $this->success(Tag::query()->orderBy('usage_count', 'desc')->limit(200)->get());
    }
}
