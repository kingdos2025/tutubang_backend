<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            // 生图提示词编译参考的角色外观锚点；仅作者与管理员可见，不下发普通用户端。
            $table->longText('image_appearance')->nullable()->after('play_guide');
        });
    }

    public function down(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            $table->dropColumn('image_appearance');
        });
    }
};
