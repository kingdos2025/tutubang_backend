<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\GenericResource;
use App\Http\Resources\Api\V1\WorldBookResource;
use App\Models\WorldBook;
use App\Models\WorldBookEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    public function entries(int $id): JsonResponse
    {
        $book = $this->query()->findOrFail($id);

        return $this->success(GenericResource::collection($book->entries()->orderBy('sort_order')->get()));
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
