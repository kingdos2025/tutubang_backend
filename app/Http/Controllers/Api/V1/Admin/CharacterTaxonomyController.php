<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\CharacterResource;
use App\Models\Character;
use App\Services\CharacterTaxonomyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

/** 管理台：角色卡平台分类的 AI 标注、人工修正与词表读取 */
class CharacterTaxonomyController extends ApiController
{
    public function terms(CharacterTaxonomyService $service): JsonResponse
    {
        $this->requireAdmin();

        return $this->success($service->payload());
    }

    /** 手工设置角色卡分类（最多 3 个，形式必须且仅 1 个） */
    public function update(Request $request, int $character, CharacterTaxonomyService $service): JsonResponse
    {
        $this->requireAdmin();
        $data = $request->validate([
            'term_slugs' => 'required|array|min:1|max:'.$service->maxTerms(),
            'term_slugs.*' => 'required|string|max:64',
        ]);

        $model = Character::query()->findOrFail($character);
        try {
            $model = $service->syncTerms($model, $data['term_slugs'], [
                'source' => 'manual',
                'confidence' => null,
                'model' => null,
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        return $this->success(new CharacterResource($model), '角色卡分类已保存');
    }

    /** 调用当前启用的对话模型分析单张卡；force=true 时覆盖已有分类 */
    public function classify(Request $request, int $character, CharacterTaxonomyService $service): JsonResponse
    {
        $this->requireAdmin();
        $data = $request->validate(['force' => 'nullable|boolean']);
        $model = Character::query()->findOrFail($character);
        @set_time_limit(180);

        try {
            $result = $service->classify($model, (bool) ($data['force'] ?? false));
        } catch (Throwable $e) {
            $service->markFailed($model, $e->getMessage());

            return $this->fail($e->getMessage(), 502);
        }

        return $this->success([
            'character' => new CharacterResource($result['character']),
            'reused' => (bool) $result['reused'],
            'model' => $result['model'],
            'term_slugs' => $result['term_slugs'],
            'confidence' => $result['confidence'],
        ], $result['reused'] ? '已存在分类，直接复用' : '角色卡分类已补充');
    }
}
