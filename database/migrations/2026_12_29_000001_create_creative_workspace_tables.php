<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 用户级服装资产。owner_character_id 为空表示通用服装，否则仅属于该角色。
        Schema::create('outfits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('owner_character_id')->nullable();
            $table->string('name', 120);
            $table->string('category', 80)->default('');
            $table->text('tags');
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'sort_order'], 'outfits_user_order_idx');
            $table->foreign('owner_character_id')->references('id')->on('characters')->nullOnDelete();
        });

        // 当前对话穿着的服装。每条会话一条；手写 tags 用于未入库的一次性穿搭。
        Schema::create('chat_outfit_states', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('chat_session_id')->unique();
            $table->unsignedBigInteger('outfit_id')->nullable();
            $table->text('custom_tags')->nullable();
            $table->timestamps();

            $table->foreign('chat_session_id')->references('id')->on('chat_sessions')->cascadeOnDelete();
            $table->foreign('outfit_id')->references('id')->on('outfits')->nullOnDelete();
        });

        // 每个用户名下每个角色一行，控制该角色和旁白的 TTS 音色。
        Schema::create('character_voice_bindings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('character_id');
            $table->string('voice_id', 128);
            $table->string('narrator_voice_id', 128)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'character_id'], 'character_voice_user_char_unique');
            $table->foreign('character_id')->references('id')->on('characters')->cascadeOnDelete();
        });

        Schema::create('creative_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('chat_session_id');
            $table->unsignedBigInteger('chat_message_id')->nullable();
            $table->string('type', 24); // storyboard / manga / voice
            $table->string('status', 24)->default('queued');
            $table->json('params')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('total_items')->default(0);
            $table->unsignedInteger('completed_items')->default(0);
            $table->unsignedInteger('failed_items')->default(0);
            $table->unsignedBigInteger('next_event_seq')->default(0);
            $table->string('provider', 64)->nullable();
            $table->string('model', 128)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['chat_message_id', 'type', 'id'], 'creative_runs_message_type_idx');
            $table->index(['chat_session_id', 'id'], 'creative_runs_session_idx');
            $table->index(['user_id', 'status'], 'creative_runs_user_status_idx');
            $table->foreign('chat_session_id')->references('id')->on('chat_sessions')->cascadeOnDelete();
            $table->foreign('chat_message_id')->references('id')->on('chat_messages')->cascadeOnDelete();
        });

        Schema::create('creative_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('creative_run_id');
            $table->string('type', 24); // shot / panel / clip
            $table->unsignedInteger('position')->default(0);
            $table->unsignedInteger('page_index')->nullable();
            $table->string('title', 160)->nullable();
            $table->string('status', 24)->default('pending');
            $table->json('spec')->nullable();
            $table->text('prompt')->nullable();
            $table->text('negative')->nullable();
            $table->string('aspect_ratio', 16)->nullable();
            $table->string('artifact_type', 24)->nullable();
            $table->string('file', 255)->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('billed_points')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['creative_run_id', 'position'], 'creative_items_run_position_idx');
            $table->index(['creative_run_id', 'status'], 'creative_items_run_status_idx');
            $table->foreign('creative_run_id')->references('id')->on('creative_runs')->cascadeOnDelete();
        });

        Schema::create('creative_events', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('creative_run_id');
            $table->unsignedBigInteger('creative_item_id')->nullable();
            $table->unsignedBigInteger('seq');
            $table->string('type', 64);
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['creative_run_id', 'seq'], 'creative_events_run_seq_unique');
            $table->index(['creative_run_id', 'id'], 'creative_events_run_id_idx');
            $table->foreign('creative_run_id')->references('id')->on('creative_runs')->cascadeOnDelete();
            $table->foreign('creative_item_id')->references('id')->on('creative_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creative_events');
        Schema::dropIfExists('creative_items');
        Schema::dropIfExists('creative_runs');
        Schema::dropIfExists('character_voice_bindings');
        Schema::dropIfExists('chat_outfit_states');
        Schema::dropIfExists('outfits');
    }
};
