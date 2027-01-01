<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\CharacterResource;
use App\Models\Character;
use App\Models\ModelPreset;
use App\Models\Tag;
use App\Models\WorldBook;
use App\Services\CharacterCardImportService;
use App\Services\TaskProgressService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CharacterController extends CrudController
{
    protected string $model = Character::class;

    protected string $resource = CharacterResource::class;

    protected array $with = ['tags', 'taxonomyTerms', 'creator'];

    protected array $filters = ['status', 'visibility', 'creator_id', 'lead', 'source', 'card_level', 'taxonomy_status', 'play_guide_status'];

    protected array $searchable = ['name', 'play_guide'];

    protected array $searchableRelations = ['tags'];

    protected array $searchableJson = ['tags_raw'];

    protected array $sortable = [
        'likes_count',
        'chats_count',
        'views_count',
        'favorites_count',
        'rating',
        'published_at',
        'created_at',
        'grade',
    ];

    protected ?string $creatorColumn = 'creator_id';

    public function __construct()
    {
        $rules = [
            'name' => 'required|string|max:191',
            'slug' => 'nullable|string|max:191',
            'description' => 'nullable|string',
            'play_guide' => 'nullable|string',
            'image_appearance' => 'nullable|string',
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
            'rating' => 'nullable|numeric|min:0|max:5',
            'grade' => 'nullable|in:R,SR,SSR,UR',
            'language' => 'nullable|string|max:32',
            'default_preset_id' => 'nullable|integer',
            'default_world_book_id' => 'nullable|integer',
            'tag_ids' => 'nullable|array',
            'tag_ids.*' => 'integer|exists:tags,id',
        ];

        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(fn (string $rule): string => 'sometimes|'.$rule)->all();
    }

    /**
     * 角色卡写权限：所有登录用户都可以创建自己的角色卡（草稿 / 私密），
     * 编辑 / 删除 / 发布则必须由管理员或角色所有者本人操作（在 update/destroy/publish 中校验）。
     */
    protected function authorizeWrite(): void
    {
        if (! $this->user()) {
            abort(401, '请先登录');
        }
    }

    /**
     * 读可见性：管理员读全部；普通用户与创作者只能读「自己的角色」或「已发布且公开 / 仅链接可见的角色」，
     * 避免同租户用户通过 /characters 列表或详情看到他人的私密草稿与系统提示词。
     */
    protected function query(): Builder
    {
        $query = parent::query();
        $user = $this->user();
        if ($user && ! $user->isAdmin()) {
            $query->where(function (Builder $q) use ($user): void {
                $q->where('creator_id', $user->id)
                    ->orWhere(function (Builder $public): void {
                        $public->where('status', 'published')
                            ->whereIn('visibility', ['public', 'unlisted']);
                    });
            });
        }

        if (request()->route()?->getActionMethod() === 'index') {
            $sort = request()->string('sort', $this->orderBy)->toString();
            $direction = request()->string('direction', 'desc')->toString() === 'asc' ? 'asc' : 'desc';
            if ($sort === 'hot') {
                // 与前端 mapCharacter.hot 一致：likes + chats + favorites
                $query->orderByRaw('(COALESCE(likes_count, 0) + COALESCE(chats_count, 0) + COALESCE(favorites_count, 0)) '.$direction);
                $query->orderBy('id', $direction);
            } elseif ($sort === 'latest') {
                // 与前端 mapCharacter.createdAt 一致：优先 published_at，其次 created_at
                $query->orderByRaw('COALESCE(published_at, created_at) '.$direction);
                $query->orderBy('id', $direction);
            }
        }

        return $query;
    }

    protected function validated(string $action): array
    {
        $data = parent::validated($action);
        unset($data['tag_ids']);
        $user = $this->user();

        if ($user && ! $user->isAdmin()) {
            if ($action === 'store') {
                // 普通用户的角色一律先进入草稿；发布走 publish 接口并做内容校验，不能通过创建 / 编辑直接上架。
                $data['status'] = 'draft';
                $data['source'] = 'created';
                unset($data['published_at']);
            }
            if ($action === 'update') {
                unset($data['status'], $data['published_at'], $data['source']);
            }
            // 卡片评级由管理员在后台维护，普通创作者不能自行填写或修改。
            unset($data['rating'], $data['grade']);
        }

        if (array_key_exists('default_preset_id', $data) && $data['default_preset_id'] !== null) {
            $this->assertReferenceAccess('default_preset_id', (int) $data['default_preset_id'], $user);
        }
        if (array_key_exists('default_world_book_id', $data) && $data['default_world_book_id'] !== null) {
            $this->assertReferenceAccess('default_world_book_id', (int) $data['default_world_book_id'], $user);
        }

        return $data;
    }

    protected function assertReferenceAccess(string $field, int $id, $user): void
    {
        $tenantOk = false;
        $allowed = false;
        if ($field === 'default_preset_id') {
            $preset = ModelPreset::find($id);
            if (! $preset) {
                throw ValidationException::withMessages([$field => ['所选预设不存在']]);
            }
            $tenantOk = $user->isSuperAdmin() || $preset->tenant_id === null || (int) $preset->tenant_id === (int) $user->tenant_id;
            $allowed = $user->isAdmin() || $preset->is_public || $preset->is_default || (int) $preset->created_by === (int) $user->id;
        } else {
            $book = WorldBook::find($id);
            if (! $book) {
                throw ValidationException::withMessages([$field => ['所选世界书不存在']]);
            }
            $tenantOk = $user->isSuperAdmin() || $book->tenant_id === null || (int) $book->tenant_id === (int) $user->tenant_id;
            $allowed = $user->isAdmin() || $book->is_public || (int) $book->creator_id === (int) $user->id;
        }
        if (! ($tenantOk && $allowed)) {
            throw ValidationException::withMessages([$field => ['无权使用该项配置']]);
        }
    }

    protected function ensureOwner(Character $character): void
    {
        $user = $this->user();
        if (! $user || (! $user->isAdmin() && (int) $character->creator_id !== (int) $user->id)) {
            abort(403, '只能管理自己的角色卡');
        }
    }

    /**
     * 批量删除角色卡：仅管理员或角色所有者可操作，单次最多 100 张。
     * 全部校验通过后在事务内统一删除，任一角色不存在或无权操作时不产生部分删除。
     */
    public function batchDestroy(Request $request): JsonResponse
    {
        $this->authorizeWrite();
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|distinct|min:1',
        ]);
        $ids = array_values(array_unique(array_map('intval', $data['ids'])));

        return DB::transaction(function () use ($ids): JsonResponse {
            $characters = $this->query()
                ->whereIn('characters.id', $ids)
                ->lockForUpdate()
                ->get();

            if ($characters->count() !== count($ids)) {
                return $this->fail('部分角色卡不存在或已删除，请刷新列表后重试', 404);
            }

            foreach ($characters as $character) {
                $this->ensureOwner($character);
            }

            foreach ($characters as $character) {
                $character->delete();
                $this->afterWrite('delete', $character);
            }

            $this->audit('character.batch_delete', 'character', null, [
                'ids' => $ids,
                'count' => count($ids),
                // 审计摘要保留前 20 个名称，避免批量操作把日志体积放大过多
                'names' => $characters->pluck('name')->take(20)->values()->all(),
            ]);

            return $this->success([
                'deleted_ids' => $ids,
                'deleted_count' => count($ids),
            ], '已删除 '.count($ids).' 张角色卡');
        });
    }

    public function store(): JsonResponse
    {
        $this->authorizeWrite();
        $data = $this->validated('store');
        $user = $this->user();
        if ($user && ! $user->isSuperAdmin() && $user->tenant_id) {
            $data['tenant_id'] = $user->tenant_id;
        }
        $data['creator_id'] = $user->id;
        if (empty($data['visibility'])) {
            $data['visibility'] = 'private';
        }
        if (empty($data['status'])) {
            $data['status'] = 'draft';
        }
        $model = Character::create($data);
        $this->afterWrite('create', $model);

        return $this->success(new CharacterResource($model->fresh(['tags', 'creator'])), '创建成功', 201);
    }

    public function update(int $id): JsonResponse
    {
        $this->authorizeWrite();
        $model = $this->query()->findOrFail($id);
        $this->ensureOwner($model);
        $data = $this->validated('update');
        $model->update($data);
        $this->afterWrite('update', $model);

        return $this->success(new CharacterResource($model->fresh(['tags', 'creator'])), '更新成功');
    }

    public function destroy(int $id): JsonResponse
    {
        $this->authorizeWrite();
        $model = $this->query()->findOrFail($id);
        $this->ensureOwner($model);
        $model->delete();
        $this->afterWrite('delete', $model);

        return $this->success(null, '删除成功');
    }

    protected function afterWrite(string $action, $model): void
    {
        if (request()->has('tag_ids')) {
            $ids = request()->input('tag_ids', []);
            $model->tags()->sync(is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : []);
        }

        event(new ResourceChanged(
            resource: 'characters',
            action: $action,
            payload: ['id' => $model->id, 'name' => $model->name, 'status' => $model->status],
            tenantId: $model->tenant_id ? (int) $model->tenant_id : null,
            userId: $this->user()?->id,
        ));
    }

    public function publish(int $id, TaskProgressService $tasks): JsonResponse
    {
        $this->authorizeWrite();
        $character = $this->query()->findOrFail($id);
        $this->ensureOwner($character);
        $user = $this->user();

        if (! $user->isAdmin()) {
            if (trim((string) $character->name) === '') {
                return $this->fail('请先填写角色名称', 422);
            }
            if (mb_strlen(trim((string) $character->creator_notes)) < 32) {
                return $this->fail('发布前请先填写至少 32 个字的创作者备注', 422);
            }
            if (trim((string) $character->description) === '' && trim((string) $character->first_mes) === '') {
                return $this->fail('发布前请至少填写角色描述或开场白', 422);
            }
        }

        $visibility = in_array($character->visibility, ['private', 'unlisted', 'public'], true)
            ? $character->visibility
            : 'public';

        $character->update([
            'status' => 'published',
            'visibility' => $visibility,
            'published_at' => $character->published_at ?? now(),
        ]);
        $this->afterWrite('publish', $character);
        $this->audit('character.publish', 'character', $character->id, [
            'name' => $character->name,
            'visibility' => $visibility,
        ]);
        if ((int) $character->creator_id === (int) $user->id) {
            $tasks->bump($user, 'publish_card', 1);
        }

        return $this->success(new CharacterResource($character->fresh(['tags', 'creator'])), '发布成功');
    }

    /** 下架回草稿：仅本人或管理员 */
    public function unpublish(int $id): JsonResponse
    {
        $this->authorizeWrite();
        $character = $this->query()->findOrFail($id);
        $this->ensureOwner($character);
        $character->update(['status' => 'draft']);
        $this->afterWrite('unpublish', $character);
        $this->audit('character.unpublish', 'character', $character->id, ['name' => $character->name]);

        return $this->success(new CharacterResource($character->fresh(['tags', 'creator'])), '已下架为草稿');
    }

    /**
     * 导入角色卡文件（SillyTavern 兼容）。
     *
     * 支持：
     * - multipart/form-data 上传 file：.png（读取 ccv3 / chara 元数据并保存原图为头像）或 .json；
     * - multipart/form-data 上传 content_compressed（gzip / zlib 压缩的 JSON）+ 可选 avatar（PNG/JPEG/WebP）：
     *   前端对体积较大的角色卡先压缩元数据再上传，显著减小请求体积，避免慢网络下上传超时；
     * - JSON 请求体 content：Chara Card V1 / V2 / V3 JSON 文本（兼容旧版粘贴导入）。
     */
    public function import(Request $request, CharacterCardImportService $importer): JsonResponse
    {
        $this->authorizeWrite();
        $data = $request->validate([
            'content' => 'required_without_all:file,content_compressed|string',
            // 线上 PHP 允许 256MB；部分 Chub PNG 角色卡超过 20MB，放宽到 64MB 以保留原图与内嵌元数据
            'file' => 'nullable|file|max:65536',
            // 压缩后的角色卡 JSON（gzip 或 zlib），压缩前最大 64MB，避免异常数据展开后占满内存
            'content_compressed' => 'required_without_all:file,content|file|max:65536',
            'avatar' => 'nullable|file|mimetypes:image/png,image/jpeg,image/webp|max:20480',
            'name' => 'nullable|string|max:191',
        ]);

        $upload = $request->file('file');
        $compressed = $request->file('content_compressed');
        $avatar = $request->file('avatar');

        if ($upload) {
            $raw = (string) file_get_contents($upload->getRealPath());
            $isPng = str_starts_with($raw, "\x89PNG\r\n\x1a\n");
            $originalName = pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME);
        } elseif ($compressed) {
            $raw = $this->decodeCompressedCard($compressed);
            $isPng = false;
            $originalName = null;
        } else {
            $raw = (string) $data['content'];
            $isPng = false;
            $originalName = null;
        }

        if ($raw === '') {
            return $this->fail('角色卡文件内容为空', 422);
        }

        $avatarRaw = null;
        $avatarExt = null;
        if ($avatar) {
            $avatarRaw = (string) file_get_contents($avatar->getRealPath());
            $avatarExt = match ($avatar->getMimeType()) {
                'image/png' => 'png',
                'image/jpeg' => 'jpg',
                'image/webp' => 'webp',
                default => throw ValidationException::withMessages([
                    'avatar' => ['头像仅支持 PNG / JPEG / WebP 图片'],
                ]),
            };
        }

        try {
            $result = $importer->importFromRaw(
                $raw,
                $isPng,
                $originalName,
                $this->user()?->id,
                $this->tenantId(),
                $data['name'] ?? null,
                $avatarRaw,
                $avatarExt,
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
     * 解压前端上传的角色卡 JSON（gzip 或 zlib；解压上限 64MB）。
     */
    private function decodeCompressedCard(UploadedFile $file): string
    {
        $bytes = (string) $file->get();
        $limit = 64 * 1024 * 1024;

        if (str_starts_with($bytes, "\x1f\x8b")) {
            $decoded = @gzdecode($bytes, $limit);
        } else {
            $decoded = @gzuncompress($bytes, $limit);
            if ($decoded === false) {
                $decoded = @gzinflate($bytes, $limit);
            }
        }

        if (! is_string($decoded) || $decoded === '') {
            throw ValidationException::withMessages([
                'content_compressed' => ['角色卡压缩数据无法解压，请重新选择文件'],
            ]);
        }

        return $decoded;
    }

    /**
     * 角色卡头像 / 封面图（导入的 PNG 原图，公开只读，随机 UUID 文件名）。
     */
    public function avatarFile(string $file): BinaryFileResponse|JsonResponse
    {
        if (! preg_match('/^[a-f0-9-]{36}\.(png|jpe?g|webp)$/i', $file)) {
            return $this->fail('文件不存在', 404);
        }

        $path = storage_path('app/characters').DIRECTORY_SEPARATOR.$file;
        if (! is_file($path)) {
            return $this->fail('文件不存在', 404);
        }

        $mime = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };

        return response()->file($path, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$file.'"',
            'Cache-Control' => 'public, max-age=2592000',
        ]);
    }

    public function tags(): JsonResponse
    {
        return $this->success(Tag::query()->orderBy('usage_count', 'desc')->limit(200)->get());
    }
}
