<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\CharacterTaxonomyService;
use Illuminate\Http\JsonResponse;

/** 公开平台分类词表：前端大厅入口、分类筛选与悬停判据使用 */
class TaxonomyController extends ApiController
{
    public function index(CharacterTaxonomyService $service): JsonResponse
    {
        return $this->success($service->payload());
    }
}
