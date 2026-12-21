<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\PublicCharacterResource;
use App\Models\Character;
use App\Models\Tag;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 公开只读接口（游客可访问）。
 *
 * 用途：前端首页允许未登录用户预览角色列表 —— 逛得下去，但要动手就必须登录。
 *
 * 安全边界（重要）：
 * - 只暴露 status=published 且 visibility=public 的角色，草稿 / 私密 / 归档一律不可见；
 * - 只读，没有任何写操作；
 * - CharacterResource 里包含 system_prompt / first_mes 等创作字段，
 *   公开接口改用 PublicCharacterResource 裁剪，避免泄露创作者私有的提示词设定；
 * - 标签只暴露名称与使用次数。
 */
class PublicController extends ApiController
{
    /** 公开可见的角色：已发布 + 公开可见 */
    protected function publishedQuery()
    {
        // 游客只能看到「平台全局」与「默认租户（药草88号）」下的已发布公开角色。
        // 租户 id 由自增决定，这里按 slug 动态取，避免写死 id。
        $tenantIds = Tenant::query()
            ->where('status', 'active')
            ->pluck('id')
            ->all();

        return Character::query()
            ->where('status', 'published')
            ->where('visibility', 'public')
            ->where(function ($q) use ($tenantIds): void {
                $q->whereNull('tenant_id');
                if ($tenantIds) {
                    $q->orWhereIn('tenant_id', $tenantIds);
                }
            })
            ->with(['tags', 'taxonomyTerms', 'creator:id,name']);
    }

    /** @return string[] */
    protected function csvInput(Request $request, string $key): array
    {
        $raw = $request->input($key);
        if (is_string($raw)) {
            $raw = preg_split('/\s*[,，]\s*/u', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(fn ($value): string => strtolower(trim((string) $value)), $raw),
            fn (string $value): bool => $value !== ''
        )));
    }

    /**
     * 公开角色列表：首页发现页 / 分类 / 排序。
     * GET /api/v1/public/characters
     */
    public function characters(Request $request): JsonResponse
    {
        $query = $this->publishedQuery();

        if ($request->filled('tag')) {
            $tag = (string) $request->string('tag')->toString();
            $query->whereHas('tags', fn ($q) => $q->where('name', 'like', '%'.$tag.'%'));
        }

        // 平台分类筛选：按分类维度可多选（同维度 OR），不同维度之间 AND
        foreach (['form', 'world', 'relationship', 'tone', 'mark'] as $category) {
            $slugs = $this->csvInput($request, $category);
            if ($slugs) {
                $query->whereHas('taxonomyTerms', function ($related) use ($category, $slugs): void {
                    $related->where('taxonomy_terms.category', $category)
                        ->whereIn('taxonomy_terms.slug', $slugs);
                });
            }
        }

        // 通用多标签：taxonomy=urban,female_oriented 表示同时具备所选标签（AND）
        $taxonomySlugs = $this->csvInput($request, 'taxonomy');
        if ($taxonomySlugs) {
            $taxonomySlugs = array_slice($taxonomySlugs, 0, 5);
            $query->whereHas(
                'taxonomyTerms',
                fn ($related) => $related->whereIn('taxonomy_terms.slug', $taxonomySlugs),
                '=',
                count($taxonomySlugs)
            );
        }

        if ($request->filled('card_level')) {
            $levels = array_values(array_intersect(
                array_map('strtoupper', $this->csvInput($request, 'card_level')),
                ['V1', 'V2', 'V3']
            ));
            if ($levels) {
                $query->whereIn('card_level', $levels);
            }
        }

        if ($request->filled('search')) {
            $keyword = '%'.$request->string('search')->toString().'%';
            $query->where(function ($q) use ($keyword): void {
                $q->where('name', 'like', $keyword)
                    ->orWhere('play_guide', 'like', $keyword)
                    ->orWhere('tags_raw', 'like', $keyword)
                    ->orWhereHas('tags', fn ($related) => $related->where('name', 'like', $keyword))
                    ->orWhereHas('taxonomyTerms', function ($related) use ($keyword): void {
                        $related->where('taxonomy_terms.name', 'like', $keyword)
                            ->orWhere('taxonomy_terms.slug', 'like', $keyword);
                    });
            });
        }

        if ($request->filled('lead')) {
            $query->where('lead', $request->string('lead')->toString());
        }

        if ($request->filled('source')) {
            $query->where('source', $request->string('source')->toString());
        }

        $sort = $request->string('sort', 'id')->toString();
        $direction = $request->string('direction', 'desc')->toString() === 'asc' ? 'asc' : 'desc';
        if ($sort === 'hot' || $sort === 'popular') {
            // 生成列 hot_score = likes_count + chats_count + favorites_count，可直接走复合索引
            $query->orderBy('hot_score', $direction);
            $query->orderBy('id', $direction);
        } elseif ($sort === 'latest') {
            $query->orderByRaw('COALESCE(published_at, created_at) '.$direction);
            $query->orderBy('id', $direction);
        } elseif (in_array($sort, ['id', 'likes_count', 'chats_count', 'views_count', 'favorites_count', 'rating', 'published_at', 'created_at'], true)) {
            $query->orderBy($sort, $direction);
            if ($sort !== 'id') {
                $query->orderBy('id', $direction);
            }
        } else {
            $query->orderBy('id', $direction);
        }

        $perPage = min(max($request->integer('per_page', 24), 1), 60);

        return $this->success(PublicCharacterResource::collection(
            $query->paginate($perPage)
        ));
    }

    /**
     * 公开角色详情：进入对话前的预览。
     * GET /api/v1/public/characters/{id}
     */
    public function character(int $id): JsonResponse
    {
        $character = $this->publishedQuery()->findOrFail($id);

        return $this->success(new PublicCharacterResource($character));
    }

    /**
     * 公开标签列表：用于首页分类筛选。
     * GET /api/v1/public/tags
     */
    public function tags(): JsonResponse
    {
        return $this->success(
            Tag::query()
                ->orderBy('usage_count', 'desc')
                ->limit(100)
                ->get(['id', 'name', 'slug', 'usage_count'])
        );
    }
}
