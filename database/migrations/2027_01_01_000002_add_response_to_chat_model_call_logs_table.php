<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 对话调试器补齐模型完整输出：正文 content 与可选 reasoning_content。
 *
 * 输出可能很长且包含大量换行，使用 LONGTEXT；旧记录保持 NULL，前端按“未记录输出”展示。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_model_call_logs', function (Blueprint $table): void {
            $table->longText('response_content')->nullable()->after('request_options');
            $table->longText('response_reasoning')->nullable()->after('response_content');
        });
    }

    public function down(): void
    {
        Schema::table('chat_model_call_logs', function (Blueprint $table): void {
            $table->dropColumn(['response_content', 'response_reasoning']);
        });
    }
};
