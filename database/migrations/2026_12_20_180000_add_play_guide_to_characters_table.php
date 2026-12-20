<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            // 用户端展示的「游玩攻略」：独立于角色卡提示词（description/personality/...），可安全下发客户端。
            $table->longText('play_guide')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            $table->dropColumn('play_guide');
        });
    }
};
