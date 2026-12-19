<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\CharacterResource;
use App\Models\Character;
use App\Models\Tag;
use App\Services\CharacterCardImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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

    /**
     * 导入角色卡文件（SillyTavern 兼容）。
     *
     * 支持：
     * - multipart/form-data 上传 file：.png（读取 ccv3 / chara 元数据并保存原图为头像）或 .json；
     * - JSON 请求体 content：Chara Card V1 / V2 / V3 JSON 文本（兼容旧版粘贴导入）。
     */
    public function import(Request $request, CharacterCardImportService $importer): JsonResponse
    {
        $this->authorizeWrite();
        $data = $request->validate([
            'content' => 'required_without:file|string',
            'file' => 'nullable|file|max:20480',
            'name' => 'nullable|string|max:191',
        ]);

        $upload = $request->file('file');
        $raw = $upload
            ? (string) file_get_contents($upload->getRealPath())
            : (string) $data['content'];

        if ($raw === '') {
            return $this->fail('角色卡文件内容为空', 422);
        }

        $isPng = str_starts_with($raw, "\x89PNG\r\n\x1a\n");
        $originalName = $upload
            ? pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME)
            : null;

        try {
            $result = $importer->importFromRaw(
                $raw,
                $isPng,
                $originalName,
                $this->user()?->id,
                $this->tenantId(),
                $data['name'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        $character = $result['character'];
        $this->afterWrite('import', $character);
        $this->audit('character.import', 'character', $character->id, [
            'name' => $character->name,
            'format' => $isPng ? 'png' : 'json',
            'embedded_world_book' => $result['world_book']?->id,
            'embedded_entries' => $result['entries_count'],
        ]);

        $message = $result['world_book']
            ? '导入成功，已同时导入内嵌世界书（'.$result['entries_count'].' 条）并绑定到角色'
            : '导入成功';

        return $this->success(new CharacterResource($character), $message, 201);
    }

    /**
     * 角色卡头像 / 封面图（导入的 PNG 原图，公开只读，随机 UUID 文件名）。
     */
    public function avatarFile(string $file): BinaryFileResponse|JsonResponse
    {
        if (! preg_match('/^[a-f0-9-]{36}\.png$/i', $file)) {
            return $this->fail('文件不存在', 404);
        }

        $path = storage_path('app/characters').DIRECTORY_SEPARATOR.$file;
        if (! is_file($path)) {
            return $this->fail('文件不存在', 404);
        }

        return response()->file($path, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="'.$file.'"',
            'Cache-Control' => 'public, max-age=2592000',
        ]);
    }

    public function tags(): JsonResponse
    {
        return $this->success(Tag::query()->orderBy('usage_count', 'desc')->limit(200)->get());
    }
}
