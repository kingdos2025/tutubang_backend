<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Character;
use App\Models\CharacterVoiceBinding;
use App\Services\MiniMaxMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CharacterVoiceController extends ApiController
{
    public function show(int $character): JsonResponse
    {
        $row = $this->ownedCharacter($character);
        $binding = CharacterVoiceBinding::query()
            ->where('user_id', $this->user()->id)
            ->where('character_id', $row->id)
            ->first();

        return $this->success([
            'character_id' => $row->id,
            'voice_id' => $binding?->voice_id,
            'narrator_voice_id' => $binding?->narrator_voice_id,
            'voices' => MiniMaxMediaService::VOICES,
        ]);
    }

    public function update(int $character, Request $request): JsonResponse
    {
        $row = $this->ownedCharacter($character);
        $voiceIds = array_column(MiniMaxMediaService::VOICES, 'id');
        $data = $request->validate([
            'voice_id' => ['required', 'string', 'max:128', \Illuminate\Validation\Rule::in($voiceIds)],
            'narrator_voice_id' => ['nullable', 'string', 'max:128', \Illuminate\Validation\Rule::in($voiceIds)],
        ]);
        $binding = CharacterVoiceBinding::updateOrCreate(
            ['user_id' => $this->user()->id, 'character_id' => $row->id],
            [
                'tenant_id' => $row->tenant_id ?: null,
                'voice_id' => $data['voice_id'],
                'narrator_voice_id' => $data['narrator_voice_id'] ?? null,
            ],
        );

        return $this->success([
            'character_id' => $row->id,
            'voice_id' => $binding->voice_id,
            'narrator_voice_id' => $binding->narrator_voice_id,
            'voices' => MiniMaxMediaService::VOICES,
        ], '角色音色已保存');
    }

    protected function ownedCharacter(int $character): Character
    {
        $row = Character::query()->findOrFail($character);
        $user = $this->user();
        $isPublic = $row->status === 'published' && in_array($row->visibility, ['public', 'unlisted'], true);
        if (! $user->isAdmin() && (int) $row->creator_id !== (int) $user->id && ! $isPublic) {
            abort(403, '只能为自己可用的角色配置音色');
        }

        return $row;
    }
}
