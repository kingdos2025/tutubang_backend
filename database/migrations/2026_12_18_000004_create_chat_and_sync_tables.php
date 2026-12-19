<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('character_id')->nullable();
            $table->unsignedBigInteger('preset_id')->nullable();
            $table->unsignedBigInteger('api_connection_id')->nullable();
            $table->string('title', 191)->nullable();
            $table->json('world_book_ids')->nullable();
            $table->json('context')->nullable();
            $table->enum('status', ['active', 'archived'])->default('active');
            $table->unsignedInteger('message_count')->default(0);
            $table->unsignedBigInteger('total_tokens')->default(0);
            $table->decimal('total_cost', 12, 6)->default(0);
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'status']);
            $table->index('character_id');
        });

        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->enum('role', ['system', 'user', 'assistant', 'tool'])->default('user');
            $table->longText('content');
            $table->longText('reasoning_content')->nullable();
            $table->json('swipes')->nullable();
            $table->unsignedInteger('active_swipe')->default(0);
            $table->unsignedInteger('tokens')->default(0);
            $table->decimal('cost', 12, 6)->default(0);
            $table->string('model', 128)->nullable();
            $table->string('provider', 64)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->enum('status', ['pending', 'completed', 'failed', 'stopped'])->default('completed');
            $table->text('error')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['session_id', 'id']);
        });

        // 兼容 xiangcaoai 现有的 PartySocket + useCollection 同步协议
        Schema::create('sync_entities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('sync_id', 191);
            $table->string('collection', 191);
            $table->string('entity_id', 191);
            $table->json('payload')->nullable();
            $table->enum('op', ['create', 'update', 'delete'])->default('create');
            $table->unsignedBigInteger('broadcast_id')->default(0);
            $table->timestamps();

            $table->unique(['sync_id', 'collection', 'entity_id'], 'sync_entity_unique');
            $table->index(['sync_id', 'broadcast_id'], 'sync_broadcast_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_entities');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_sessions');
    }
};
