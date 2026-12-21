<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CharacterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user() ?: auth('sanctum')->user();
        $isOwner = $user && $this->creator_id !== null && (int) $this->creator_id === (int) $user->id;
        $canSeePrompts = $user && ($user->isAdmin() || $isOwner);

        $data = [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'creator_id' => $this->creator_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'play_guide' => $this->play_guide,
            'play_guide_status' => $this->play_guide_status,
            'play_guide_version' => $this->play_guide_version,
            'play_guide_model' => $this->play_guide_model,
            'play_guide_generated_at' => optional($this->play_guide_generated_at)->toISOString(),
            'play_guide_error' => $this->play_guide_error,
            'tags_raw' => $this->tags_raw,
            'avatar_url' => $this->avatar_url,
            'cover_url' => $this->cover_url,
            'character_version' => $this->character_version,
            'spec' => $this->spec,
            'spec_version' => $this->spec_version,
            'card_level' => $this->card_level,
            'hot_score' => (int) ($this->hot_score ?? 0),
            'visibility' => $this->visibility,
            'status' => $this->status,
            'source' => $this->source,
            'nsfw' => (bool) $this->nsfw,
            'lead' => $this->lead ?: 'female',
            'creator_name' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'language' => $this->language,
            'taxonomy_status' => $this->taxonomy_status,
            'taxonomy_model' => $this->taxonomy_model,
            'taxonomy_version' => $this->taxonomy_version,
            'taxonomy_classified_at' => optional($this->taxonomy_classified_at)->toISOString(),
            'taxonomy_error' => $this->taxonomy_error,
            'default_preset_id' => $this->default_preset_id,
            'default_world_book_id' => $this->default_world_book_id,
            'likes_count' => $this->likes_count,
            'chats_count' => $this->chats_count,
            'views_count' => $this->views_count,
            'favorites_count' => $this->favorites_count,
            'grade' => $this->grade,
            'rating' => $this->rating,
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
                'source' => $term->pivot?->source,
                'confidence' => $term->pivot?->confidence !== null ? (float) $term->pivot->confidence : null,
                'model' => $term->pivot?->model,
                'classified_at' => $term->pivot?->classified_at
                    ? \Illuminate\Support\Carbon::parse($term->pivot->classified_at)->toISOString()
                    : null,
            ])),
            'created_at' => optional($this->created_at)->toISOString(),
            'updated_at' => optional($this->updated_at)->toISOString(),
        ];

        if ($canSeePrompts) {
            // 角色卡提示词 / 创作字段仅返回给管理员和角色作者本人，普通用户端不下发。
            $data = array_merge($data, [
                'description' => $this->description,
                'image_appearance' => $this->image_appearance,
                'creator_notes' => $this->creator_notes,
                'personality' => $this->personality,
                'scenario' => $this->scenario,
                'first_mes' => $this->first_mes,
                'mes_example' => $this->mes_example,
                'system_prompt' => $this->system_prompt,
                'post_history_instructions' => $this->post_history_instructions,
                'alternate_greetings' => $this->alternate_greetings,
            ]);
        }

        return $data;
    }
}
