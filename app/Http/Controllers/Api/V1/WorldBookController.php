<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\GenericResource;
use App\Http\Resources\Api\V1\WorldBookResource;
use App\Models\WorldBook;
use App\Models\WorldBookEntry;
use App\Services\WorldBookImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class WorldBookController extends CrudController
{
    protected string $model = WorldBook::class;

    protected string $resource = WorldBookResource::class;

    protected array $with = ['entries'];

    protected array $filters = ['status', 'creator_id'];

    protected array $searchable = ['name', 'description'];

    protected ?string $creatorColumn = 'creator_id';

    public function __construct()
    {
        $rules = [
            'name' => 'required|string|max:191',
            'description' => 'nullable|string',
            'cover_url' => 'nullable|string|max:512',
            'spec' => 'nullable|string|max:32',
            'spec_version' => 'nullable|string|max:32',
            'settings' => 'nullable|array',
            'is_public' => 'nullable|boolean',
            'status' => 'nullable|in:draft,published,archived',
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(fn (string $r): string => 'sometimes|'.$r)->all();
    }

    protected function authorizeWrite(): void
    {
        if (! $this->user()?->isCreator()) {
            abort(403, '需要创作者权限');
        }
    }

    protected function afterWrite(string $action, $model): void
    {
        event(new ResourceChanged(
            resource: 'world_books',
            action: $action,
            payload: ['id' => $model->id, 'name' => $model->name],
            tenantId: $model->tenant_id ? (int) $model->tenant_id : null,
            userId: $this->user()?->id,
        ));
    }

    /**
     * 导入世界书文件（SillyTavern World Info JSON / character_book / Risu / Novel / Agnai）。
     *
     * 支持 JSON 请求体 content 文本或 multipart file 上传；书与条目在同一事务中写入，
     * 任一条目异常会整体回滚，不会留下半成品。
     */
    public function import(Request $request, WorldBookImportService $importer): JsonResponse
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

        if (str_starts_with($raw, "\x89PNG\r\n\x1a\n")) {
            return $this->fail('世界书请使用 JSON 文件导入（SillyTavern 世界书导出格式）', 422);
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return $this->fail('无法解析世界书 JSON，请确认文件格式正确', 422);
        }

        $fallbackName = $data['name'] ?? ($upload ? pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME) : '导入的世界书');

        try {
            $result = $importer->importDecoded(
                $decoded,
                (string) $fallbackName,
                $this->user()?->id,
                $this->tenantId(),
            );
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        $book = $result['book'];
        $count = $result['entries_count'];
        $this->afterWrite('import', $book);
        $this->audit('worldbook.import', 'world_book', $book->id, [
            'name' => $book->name,
            'entries_count' => $count,
        ]);

        return $this->success([
            'world_book' => new WorldBookResource($book->fresh(['entries'])),
            'entries_count' => $count,
        ], '世界书导入成功，共 '.$count.' 条条目', 201);
    }

    public function entries(int $id, Request $request): JsonResponse
    {
        $book = $this->query()->findOrFail($id);

        $query = $book->entries()->orderBy('sort_order')->orderBy('id');
        if ($request->filled('search')) {
            $keyword = '%'.trim((string) $request->input('search')).'%';
            $query->where(function ($builder) use ($keyword): void {
                $builder->where('comment', 'like', $keyword)
                    ->orWhere('content', 'like', $keyword)
                    ->orWhere('keys', 'like', $keyword)
                    ->orWhere('keysecondary', 'like', $keyword);
            });
        }

        $perPage = min(max($request->integer('per_page', 50), 1), 100);

        return $this->success(GenericResource::collection($query->paginate($perPage)));
    }

    public function storeEntry(int $id, Request $request): JsonResponse
    {
        $this->authorizeWrite();
        $book = $this->query()->findOrFail($id);
        $data = $this->validateEntry($request);
        $data['world_book_id'] = $book->id;
        if (empty($data['uid'])) {
            $data['uid'] = (int) ($book->entries()->max('uid') ?? 0) + 1;
        }
        $entry = WorldBookEntry::create($data);
        $this->broadcastEntry('entry.create', $book, $entry);

        return $this->success(new GenericResource($entry), '条目已创建', 201);
    }

    public function updateEntry(int $id, int $entryId, Request $request): JsonResponse
    {
        $this->authorizeWrite();
        $book = $this->query()->findOrFail($id);
        $entry = $book->entries()->findOrFail($entryId);
        $entry->update($this->validateEntry($request, true));
        $this->broadcastEntry('entry.update', $book, $entry);

        return $this->success(new GenericResource($entry->fresh()), '条目已更新');
    }

    public function destroyEntry(int $id, int $entryId): JsonResponse
    {
        $this->authorizeWrite();
        $book = $this->query()->findOrFail($id);
        $entry = $book->entries()->findOrFail($entryId);
        $entry->delete();
        $this->broadcastEntry('entry.delete', $book, $entry);

        return $this->success(null, '条目已删除');
    }

    protected function validateEntry(Request $request, bool $partial = false): array
    {
        $rules = [
            'uid' => 'nullable|integer',
            'content' => 'required|string',
            'comment' => 'nullable|string|max:191',
            'keys' => 'nullable|array',
            'keysecondary' => 'nullable|array',
            'constant' => 'nullable|boolean',
            'selective' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
            'depth' => 'nullable|integer',
            'probability' => 'nullable|integer',
            'group_name' => 'nullable|string|max:191',
            'sticky' => 'nullable|integer',
            'cooldown' => 'nullable|integer',
            'scan_depth' => 'nullable|integer',
            'position' => 'nullable|integer',
            'disable' => 'nullable|boolean',
            'display_index' => 'nullable|integer',
            'add_memo' => 'nullable|boolean',
            'group_override' => 'nullable|boolean',
            'group_weight' => 'nullable|integer',
            'delay' => 'nullable|integer',
            'use_probability' => 'nullable|boolean',
            'role' => 'nullable|string|max:32',
            'vectorized' => 'nullable|boolean',
            'exclude_recursion' => 'nullable|boolean',
            'prevent_recursion' => 'nullable|boolean',
            'delay_until_recursion' => 'nullable|boolean',
            'case_sensitive' => 'nullable|boolean',
            'match_whole_words' => 'nullable|boolean',
            'use_group_scoring' => 'nullable|boolean',
            'automation_id' => 'nullable|string|max:191',
        ];

        return $request->validate($partial
            ? collect($rules)->map(fn (string $r): string => 'sometimes|'.$r)->all()
            : $rules);
    }

    protected function broadcastEntry(string $action, WorldBook $book, WorldBookEntry $entry): void
    {
        event(new ResourceChanged(
            resource: 'world_book_entries',
            action: $action,
            payload: ['world_book_id' => $book->id, 'entry_id' => $entry->id],
            tenantId: $book->tenant_id ? (int) $book->tenant_id : null,
            userId: $this->user()?->id,
        ));
    }
}
