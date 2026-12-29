<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\OutfitResource;
use App\Models\Character;
use App\Models\ChatOutfitState;
use App\Models\Outfit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OutfitController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->user();
        $query = Outfit::query()->where('user_id', $user->id);
        if ($request->filled('character_id')) {
            $characterId = (int) $request->integer('character_id');
            $query->where(function ($builder) use ($characterId): void {
                $builder->whereNull('owner_character_id')->orWhere('owner_character_id', $characterId);
            });
        }
        if ($request->filled('category')) {
            $query->where('category', (string) $request->string('category'));
        }
        $rows = $query->orderBy('sort_order')->orderByDesc('id')->get();

        return $this->success(OutfitResource::collection($rows)->resolve($request));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:80'],
            'tags' => ['required', 'string', 'max:2000'],
            'description' => ['nullable', 'string', 'max:1000'],
            'owner_character_id' => ['nullable', 'integer'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);
        $this->assertOwnerCharacter($data['owner_character_id'] ?? null);
        $outfit = Outfit::create([
            'tenant_id' => $user->tenant_id ?: null,
            'user_id' => $user->id,
            'name' => trim($data['name']),
            'category' => trim((string) ($data['category'] ?? '')),
            'tags' => $this->normalizeTags($data['tags']),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'owner_character_id' => $data['owner_character_id'] ?? null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ]);

        return $this->success(new OutfitResource($outfit), '服装已保存', 201);
    }

    public function update(Request $request, int $outfit): JsonResponse
    {
        $row = Outfit::query()->where('user_id', $this->user()->id)->findOrFail($outfit);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'category' => ['sometimes', 'nullable', 'string', 'max:80'],
            'tags' => ['sometimes', 'required', 'string', 'max:2000'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'owner_character_id' => ['sometimes', 'nullable', 'integer'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);
        if (array_key_exists('owner_character_id', $data)) {
            $this->assertOwnerCharacter($data['owner_character_id']);
        }
        if (array_key_exists('tags', $data)) {
            $data['tags'] = $this->normalizeTags($data['tags']);
        }
        if (array_key_exists('name', $data)) {
            $data['name'] = trim($data['name']);
        }
        if (array_key_exists('category', $data)) {
            $data['category'] = trim((string) ($data['category'] ?? ''));
        }
        if (array_key_exists('description', $data)) {
            $data['description'] = filled($data['description']) ? trim((string) $data['description']) : null;
        }
        $row->update($data);

        return $this->success(new OutfitResource($row->fresh()), '服装已更新');
    }

    public function destroy(int $outfit): JsonResponse
    {
        $row = Outfit::query()->where('user_id', $this->user()->id)->findOrFail($outfit);
        ChatOutfitState::query()
            ->where('user_id', $this->user()->id)
            ->where('outfit_id', $row->id)
            ->update(['outfit_id' => null]);
        $row->delete();

        return $this->success(null, '服装已删除');
    }

    protected function assertOwnerCharacter(mixed $characterId): void
    {
        if ($characterId === null || $characterId === '') {
            return;
        }
        $character = Character::query()->find((int) $characterId);
        $user = $this->user();
        if (! $character || (! $user->isAdmin() && (int) $character->creator_id !== (int) $user->id)) {
            throw ValidationException::withMessages(['owner_character_id' => ['只能绑定自己可编辑的角色']]);
        }
    }

    protected function normalizeTags(string $tags): string
    {
        $tags = str_replace(['，', "\r", "\n", ';', '；'], ',', $tags);
        $parts = array_values(array_filter(array_map('trim', explode(',', $tags)), fn ($tag) => $tag !== ''));

        return mb_substr(implode(', ', $parts), 0, 2000);
    }
}
