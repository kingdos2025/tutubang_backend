<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 生图提示词编译的模型来源配置。
 *
 * - follow_chat_model=true：跟随每个会话当前选择的对话连接与模型（默认）；
 * - follow_chat_model=false：固定使用这里维护的自定义对话连接与模型。
 *
 * tenant_id 为空表示平台全局配置；租户可以保存自己的一条覆盖配置。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('image_prompt_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->unique();
            $table->boolean('follow_chat_model')->default(true);
            $table->unsignedBigInteger('api_connection_id')->nullable();
            $table->string('model', 128)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('image_prompt_settings');
    }
};
