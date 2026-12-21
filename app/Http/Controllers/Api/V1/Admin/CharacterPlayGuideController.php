<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\CharacterResource;
use App\Models\Character;
use App\Services\CharacterPlayGuideService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** 管理台：为角色卡生成 / 重新生成面向玩家的游玩攻略（play_guide） */
class CharacterPlayGuideController extends ApiController
{
    public function generate(Request $request, int $character, CharacterPlayGuideService $service): JsonResponse
    {
        $this->requireAdmin();
        $data = $request->validate(['force' => 'nullable|boolean']);
        $model = Character::query()->findOrFail($character);
        @set_time_limit(240);

        try {
            $result = $service->generate($model, (bool) ($data['force'] ?? false));
        } catch (Throwable $e) {
            $service->markFailed($model, $e->getMessage());

            return $this->fail($e->getMessage(), 502);
        }

        $character = $result['character'];

        return $this->success([
            'character' => new CharacterResource($character),
            'reused' => (bool) $result['reused'],
            'model' => $result['model'],
            'play_guide_chars' => mb_strlen((string) $character->play_guide),
        ], $result['reused'] ? '已有游玩攻略，直接复用' : '游玩攻略已生成');
    }
}
