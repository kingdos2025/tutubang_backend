<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\OutfitResource;
use App\Models\ChatOutfitState;
use App\Models\ChatSession;
use App\Models\Outfit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ChatOutfitController extends ApiController
{
    public function show(int $chat): JsonResponse
    {
        $session = $this->session($chat);

        return $this->success($this->payload($session));
    }

    public function update(int $chat, Request $request): JsonResponse
    {
        $session = $this->session($chat);
        $data = $request->validate([
            'outfit_id' => ['nullable', 'integer'],
            'custom_tags' => ['nullable', 'string', 'max:2000'],
        ]);
        $outfit = null;
        if (! empty($data['outfit_id'])) {
            $outfit = Outfit::query()
                ->where('user_id', $this->user()->id)
                ->whereKey($data['outfit_id'])
                ->first();
            if (! $outfit || ($outfit->owner_character_id && (int) $outfit->owner_character_id !== (int) $session->character_id)) {
                throw ValidationException::withMessages(['outfit_id' => ['这套服装不存在或不属于当前角色']]);
            }
        }
        $tags = trim((string) ($data['custom_tags'] ?? ''));
        $tags = $tags !== '' ? mb_substr($tags, 0, 2000) : null;
        ChatOutfitState::updateOrCreate(
            ['chat_session_id' => $session->id],
            [
                'tenant_id' => $session->tenant_id ?: null,
                'user_id' => $this->user()->id,
                'outfit_id' => $outfit?->id,
                'custom_tags' => $outfit ? null : $tags,
            ],
        );

        return $this->success($this->payload($session), '当前穿搭已保存');
    }

    protected function session(int $chat): ChatSession
    {
        return ChatSession::query()
            ->where('user_id', $this->user()->id)
            ->findOrFail($chat);
    }

    protected function payload(ChatSession $session): array
    {
        $state = ChatOutfitState::query()
            ->with('outfit')
            ->where('chat_session_id', $session->id)
            ->first();
        $outfit = $state?->outfit;

        return [
            'session_id' => $session->id,
            'outfit_id' => $outfit?->id,
            'custom_tags' => $outfit ? '' : (string) ($state?->custom_tags ?? ''),
            'effective_tags' => $outfit ? (string) $outfit->tags : (string) ($state?->custom_tags ?? ''),
            'outfit' => $outfit ? (new OutfitResource($outfit))->resolve(request()) : null,
            'updated_at' => optional($state?->updated_at)->toISOString(),
        ];
    }
}
