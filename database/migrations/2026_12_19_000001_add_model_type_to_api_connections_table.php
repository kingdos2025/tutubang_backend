<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_connections', function (Blueprint $table) {
            // chat = 对话模型，image = 生图模型，tts = 语音合成模型
            $table->string('model_type', 16)->default('chat')->after('provider')->index();
        });
    }

    public function down(): void
    {
        Schema::table('api_connections', function (Blueprint $table) {
            $table->dropIndex(['model_type']);
            $table->dropColumn('model_type');
        });
    }
};
