<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 角色卡：字段对齐 SillyTavern Chara Card V3
        Schema::create('characters', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('creator_id')->nullable();
            $table->string('name', 191);
            $table->string('slug', 191)->nullable();
            $table->longText('description')->nullable();
            $table->longText('creator_notes')->nullable();
            $table->longText('personality')->nullable();
            $table->longText('scenario')->nullable();
            $table->longText('first_mes')->nullable();
            $table->longText('mes_example')->nullable();
            $table->longText('system_prompt')->nullable();
            $table->longText('post_history_instructions')->nullable();
            $table->json('alternate_greetings')->nullable();
            $table->json('tags_raw')->nullable();
            $table->string('avatar_url', 512)->nullable();
            $table->string('cover_url', 512)->nullable();
            $table->json('sprites')->nullable();
            $table->string('character_version', 64)->nullable();
            $table->string('spec', 32)->default('chara_card_v3');
            $table->string('spec_version', 32)->default('3.0');
            $table->enum('source', ['import', 'created', 'system'])->default('created');
            $table->enum('visibility', ['private', 'unlisted', 'public'])->default('public');
            $table->enum('status', ['draft', 'published', 'archived'])->default('draft');
            $table->boolean('nsfw')->default(false);
            $table->string('language', 32)->default('zh');
            $table->unsignedBigInteger('default_preset_id')->nullable();
            $table->unsignedBigInteger('default_world_book_id')->nullable();
            $table->unsignedBigInteger('likes_count')->default(0);
            $table->unsignedBigInteger('chats_count')->default(0);
            $table->unsignedBigInteger('views_count')->default(0);
            $table->unsignedBigInteger('favorites_count')->default(0);
            $table->decimal('rating', 3, 2)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'status', 'visibility']);
            $table->index('creator_id');
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('name', 191);
            $table->string('slug', 191)->nullable();
            $table->string('color', 32)->nullable();
            $table->enum('type', ['character', 'world', 'general'])->default('character');
            $table->unsignedBigInteger('usage_count')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'type']);
        });

        Schema::create('character_tag', function (Blueprint $table) {
            $table->unsignedBigInteger('character_id');
            $table->unsignedBigInteger('tag_id');
            $table->primary(['character_id', 'tag_id']);
        });

        // 世界书：对应 SillyTavern worldinfo
        Schema::create('world_books', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('creator_id')->nullable();
            $table->string('name', 191);
            $table->text('description')->nullable();
            $table->string('spec', 32)->nullable();
            $table->string('spec_version', 32)->nullable();
            $table->json('settings')->nullable();
            $table->boolean('is_public')->default(false);
            $table->enum('status', ['draft', 'published', 'archived'])->default('draft');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('world_book_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('world_book_id');
            $table->unsignedInteger('uid');
            $table->longText('content');
            $table->string('comment', 191)->nullable();
            $table->json('keys')->nullable();
            $table->json('keysecondary')->nullable();
            $table->boolean('constant')->default(false);
            $table->boolean('selective')->default(true);
            $table->unsignedInteger('sort_order')->default(100);
            $table->unsignedInteger('position')->default(0);
            $table->boolean('disable')->default(false);
            $table->unsignedInteger('display_index')->default(0);
            $table->boolean('add_memo')->default(true);
            $table->string('group_name', 191)->nullable();
            $table->boolean('group_override')->default(false);
            $table->unsignedInteger('group_weight')->default(100);
            $table->unsignedInteger('sticky')->default(0);
            $table->unsignedInteger('cooldown')->default(0);
            $table->unsignedInteger('delay')->default(0);
            $table->unsignedInteger('probability')->default(100);
            $table->boolean('use_probability')->default(true);
            $table->unsignedInteger('depth')->default(4);
            $table->string('role', 32)->nullable();
            $table->boolean('vectorized')->default(false);
            $table->boolean('exclude_recursion')->default(false);
            $table->boolean('prevent_recursion')->default(false);
            $table->boolean('delay_until_recursion')->default(false);
            $table->unsignedInteger('scan_depth')->nullable();
            $table->boolean('case_sensitive')->nullable();
            $table->boolean('match_whole_words')->nullable();
            $table->boolean('use_group_scoring')->nullable();
            $table->string('automation_id', 191)->nullable();
            $table->timestamps();

            $table->unique(['world_book_id', 'uid']);
        });

        Schema::create('character_world_book', function (Blueprint $table) {
            $table->unsignedBigInteger('character_id');
            $table->unsignedBigInteger('world_book_id');
            $table->unsignedInteger('sort_order')->default(0);
            $table->primary(['character_id', 'world_book_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('character_world_book');
        Schema::dropIfExists('world_book_entries');
        Schema::dropIfExists('world_books');
        Schema::dropIfExists('character_tag');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('characters');
    }
};
