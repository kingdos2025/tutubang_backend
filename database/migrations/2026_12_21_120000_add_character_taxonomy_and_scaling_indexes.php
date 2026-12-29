<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            // 规范后的卡结构分级：V1 / V2 / V3（由原始 spec / spec_version 推导，保留原字段兼容导入导出）
            $table->string('card_level', 4)->nullable()->after('spec_version');
            // 平台分类（形式/世界/关系/调性/标记）独立于自由标签，记录 AI 标注状态便于断点续跑
            $table->string('taxonomy_status', 16)->default('pending')->after('language');
            $table->string('taxonomy_model', 64)->nullable()->after('taxonomy_status');
            $table->string('taxonomy_version', 32)->nullable()->after('taxonomy_model');
            $table->timestamp('taxonomy_classified_at')->nullable()->after('taxonomy_version');
            $table->text('taxonomy_error')->nullable()->after('taxonomy_classified_at');
        });

        // 受控词表：分类判据、显示名、排序由平台维护；与 tags（自由标签）完全分离
        Schema::create('taxonomy_terms', function (Blueprint $table): void {
            $table->id();
            $table->string('category', 24);
            $table->string('slug', 64)->unique();
            $table->string('name', 64);
            $table->text('criteria')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['category', 'sort_order']);
        });

        // 角色卡 ↔ 平台分类多对多；反向索引 (term, character) 用于按标签筛选后回表
        Schema::create('character_taxonomy_term', function (Blueprint $table): void {
            $table->unsignedBigInteger('character_id');
            $table->unsignedBigInteger('taxonomy_term_id');
            $table->string('source', 16)->default('ai'); // ai / manual
            $table->decimal('confidence', 5, 4)->nullable();
            $table->string('model', 64)->nullable();
            $table->timestamp('classified_at')->nullable();
            $table->timestamps();
            $table->primary(['character_id', 'taxonomy_term_id']);
            $table->index(['taxonomy_term_id', 'character_id'], 'ctt_term_character_idx');
            $table->foreign('character_id', 'ctt_character_fk')
                ->references('id')->on('characters')->cascadeOnDelete();
            $table->foreign('taxonomy_term_id', 'ctt_term_fk')
                ->references('id')->on('taxonomy_terms')->cascadeOnDelete();
        });

        $config = require config_path('character_taxonomy.php');
        $now = now();
        $rows = [];
        foreach ($config['terms'] ?? [] as $term) {
            $rows[] = [
                'category' => $term['category'],
                'slug' => $term['slug'],
                'name' => $term['name'],
                'criteria' => $term['criteria'] ?? null,
                'sort_order' => (int) ($term['sort_order'] ?? 0),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($rows) {
            DB::table('taxonomy_terms')->insert($rows);
        }

        // 已有卡片回填卡结构等级（V2 698 张 / V3 24 张）
        DB::table('characters')->update([
            'card_level' => DB::raw("CASE
                WHEN spec IN ('chara_card_v3', 'ccv3') OR spec_version LIKE '3.%' THEN 'V3'
                WHEN spec IN ('chara_card_v2', 'ccv2') OR spec_version LIKE '2.%' THEN 'V2'
                ELSE 'V1'
            END"),
        ]);

        // 热度分：与前台 orderByRaw 的 likes + chats + favorites 口径一致，落成生成列供索引排序
        if (DB::getDriverName() === 'sqlite') {
            // SQLite does not support MySQL's STORED generated column + AFTER syntax.
            Schema::table('characters', function (Blueprint $table): void {
                $table->unsignedBigInteger('hot_score')->default(0);
            });
            DB::table('characters')->update([
                'hot_score' => DB::raw('COALESCE(likes_count, 0) + COALESCE(chats_count, 0) + COALESCE(favorites_count, 0)'),
            ]);
        } else {
            DB::statement(
                'ALTER TABLE characters ADD COLUMN hot_score BIGINT UNSIGNED '
                .'AS (COALESCE(likes_count, 0) + COALESCE(chats_count, 0) + COALESCE(favorites_count, 0)) STORED '
                .'AFTER favorites_count'
            );
        }

        Schema::table('characters', function (Blueprint $table): void {
            $table->index(['status', 'visibility', 'hot_score', 'id'], 'characters_status_visibility_hot_idx');
            $table->index(['status', 'visibility', 'published_at', 'id'], 'characters_status_visibility_published_idx');
            $table->index(['card_level', 'status', 'visibility', 'hot_score'], 'characters_level_listing_idx');
            $table->index(['taxonomy_status', 'id'], 'characters_taxonomy_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            $table->dropIndex('characters_status_visibility_hot_idx');
            $table->dropIndex('characters_status_visibility_published_idx');
            $table->dropIndex('characters_level_listing_idx');
            $table->dropIndex('characters_taxonomy_status_idx');
        });

        if (Schema::hasColumn('characters', 'hot_score')) {
            DB::statement('ALTER TABLE characters DROP COLUMN hot_score');
        }

        Schema::dropIfExists('character_taxonomy_term');
        Schema::dropIfExists('taxonomy_terms');

        Schema::table('characters', function (Blueprint $table): void {
            $table->dropColumn([
                'card_level',
                'taxonomy_status',
                'taxonomy_model',
                'taxonomy_version',
                'taxonomy_classified_at',
                'taxonomy_error',
            ]);
        });
    }
};
