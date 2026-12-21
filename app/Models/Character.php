<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Character extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'characters';

    protected $guarded = [];

    protected $casts = [
        'alternate_greetings' => 'array',
        'tags_raw' => 'array',
        'sprites' => 'array',
        'nsfw' => 'bool',
        'rating' => 'decimal:2',
        'published_at' => 'datetime',
        'taxonomy_classified_at' => 'datetime',
        'play_guide_generated_at' => 'datetime',
        'hot_score' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (Character $character): void {
            if (blank($character->card_level) || $character->isDirty('spec') || $character->isDirty('spec_version')) {
                $spec = $character->spec ?: 'chara_card_v3';
                $version = $character->spec_version ?: '3.0';
                $character->card_level = app(\App\Services\CharacterTaxonomyService::class)
                    ->deriveCardLevel($spec, $version);
            }
            // 作者 / 管理员手工改写攻略时记为 manual；AI 生成会同时写 status=ready，不覆盖
            if ($character->isDirty('play_guide') && ! $character->isDirty('play_guide_status')) {
                $character->play_guide_status = filled($character->play_guide) ? 'manual' : 'pending';
                $character->play_guide_error = null;
            }
        });
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'character_tag');
    }

    /** 平台分类（形式 / 世界 / 关系 / 调性 / 标记），与自由标签 tags 分离 */
    public function taxonomyTerms()
    {
        return $this->belongsToMany(
            TaxonomyTerm::class,
            'character_taxonomy_term',
            'character_id',
            'taxonomy_term_id'
        )
            ->withPivot(['source', 'confidence', 'model', 'classified_at'])
            ->withTimestamps()
            ->orderBy('taxonomy_terms.category')
            ->orderBy('taxonomy_terms.sort_order');
    }

    public function worldBooks()
    {
        return $this->belongsToMany(WorldBook::class, 'character_world_book')->withPivot('sort_order');
    }

    public function sessions()
    {
        return $this->hasMany(ChatSession::class, 'character_id');
    }
}
