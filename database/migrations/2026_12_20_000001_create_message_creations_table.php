<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 每条角色回复专属的 AI 创作产物：翻译 / 生图 / 语音。
        // 复制是纯前端操作，不产生服务端记录；失败记录保留用于排查与重试。
        Schema::create('message_creations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('chat_session_id');
            $table->unsignedBigInteger('chat_message_id');
            $table->string('type', 20);   // translation / image / voice
            $table->string('status', 20)->default('pending'); // pending / completed / failed
            $table->char('source_hash', 64);
            $table->longText('source_text');
            $table->json('params')->nullable();
            $table->json('result')->nullable();
            $table->string('provider', 64)->nullable();
            $table->string('model', 128)->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestamps();

            $table->index(['chat_message_id', 'type', 'id'], 'mc_message_type_idx');
            $table->index(['chat_session_id', 'type', 'id'], 'mc_session_type_idx');
            $table->index(['user_id', 'id']);
            $table->foreign('chat_message_id')->references('id')->on('chat_messages')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_creations');
    }
};
