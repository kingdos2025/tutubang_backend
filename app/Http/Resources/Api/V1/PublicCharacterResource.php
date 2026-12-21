<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 游客可见的角色卡资源。
 *
 * 与 CharacterResource 的差异：刻意不返回创作者的私有设定
 * （description / system_prompt / first_mes / mes_example / scenario / creator_notes / personality /
 * post_history_instructions / alternate_greetings / spec / world_book 等），
 * 只保留「逛店」需要的展示信息，避免未登录用户把创作者的提示词设定爬走。
 * 用户可见的攻略文本只来自独立字段 play_guide。
 */
class PublicCharacterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'play_guide' => $this->play_guide,
            'avatar_url' => $this->avatar_url,
            'cover_url' => $this->cover_url,
            'source' => $this->source,
            'nsfw' => (bool) $this->nsfw,
            'lead' => $this->lead ?: 'female',
            'language' => $this->language,
            'creator_id' => $this->creator_id,
            'creator_name' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'likes_count' => $this->likes_count,
            'chats_count' => $this->chats_count,
            'views_count' => $this->views_count,
            'favorites_count' => $this->favorites_count,
            'grade' => $this->grade,
            'rating' => $this->rating,
            'card_level' => $this->card_level,
            'hot_score' => (int) ($this->hot_score ?? 0),
            'published_at' => optional($this->published_at)->toISOString(),
            'tags' => $this->whenLoaded('tags', fn () => $this->tags->map(fn ($tag) => [
                'id' => $tag->id,
                'name' => $tag->name,
                'slug' => $tag->slug,
            ])),
            'taxonomy_terms' => $this->whenLoaded('taxonomyTerms', fn () => $this->taxonomyTerms->map(fn ($term) => [
                'id' => $term->id,
                'category' => $term->category,
                'slug' => $term->slug,
                'name' => $term->name,
            ])),
            'created_at' => optional($this->created_at)->toISOString(),
        ];
    }
}
