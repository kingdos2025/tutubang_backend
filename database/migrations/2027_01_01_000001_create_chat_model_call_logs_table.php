<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 对话调试器：记录每次真实发往上游模型的最终请求（含组装后的完整提示词）。
 *
 * 仅超级管理员可查看；日志不存 API Key / 请求头 / 上游地址。
 * 故意不建外键：会话被用户软删除后仍要保留调试记录，管理员彻底删除会话时由业务层显式清理。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_model_call_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('chat_session_id')->nullable();
            // 触发本次调用的用户消息（发送消息 / 重新生成时均指向最后一条用户消息）。
            $table->unsignedBigInteger('chat_message_id')->nullable();
            $table->unsignedBigInteger('assistant_message_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('character_id')->nullable();
            $table->unsignedBigInteger('preset_id')->nullable();
            $table->unsignedBigInteger('api_connection_id')->nullable();

            // 调用时快照，方便在会话 / 用户 / 角色 / 预设改动后仍能还原当时的上下文。
            $table->string('session_title', 191)->nullable();
            $table->string('user_name', 191)->nullable();
            $table->string('user_email', 191)->nullable();
            $table->string('character_name', 191)->nullable();
            $table->string('preset_name', 191)->nullable();
            $table->string('provider', 64)->nullable();
            $table->string('model', 128)->nullable();

            $table->string('call_type', 24)->default('send');
            $table->string('status', 24)->default('pending');
            $table->unsignedInteger('message_count')->default(0);
            $table->unsignedInteger('prompt_chars')->default(0);
            // 完整的上游请求体（messages 为最终提示词）与去掉 messages 后的参数摘要。
            $table->longText('request_payload')->nullable();
            $table->longText('request_options')->nullable();

            $table->unsignedInteger('latency_ms')->nullable();
            $table->unsignedInteger('total_tokens')->default(0);
            $table->decimal('cost', 12, 6)->nullable();
            $table->string('finish_reason', 64)->nullable();
            $table->unsignedInteger('output_chars')->default(0);
            $table->unsignedInteger('reasoning_chars')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['chat_session_id', 'id'], 'chat_call_session_idx');
            $table->index(['status', 'created_at'], 'chat_call_status_idx');
            $table->index(['user_id', 'id'], 'chat_call_user_idx');
            $table->index(['model', 'created_at'], 'chat_call_model_idx');
            $table->index('created_at', 'chat_call_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_model_call_logs');
    }
};
