<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            // AI 攻略生成状态：pending / ready / manual / failed；play_guide 正文仍是唯一展示来源
            $table->string('play_guide_status', 16)->default('pending')->after('play_guide');
            $table->string('play_guide_version', 32)->nullable()->after('play_guide_status');
            $table->string('play_guide_model', 64)->nullable()->after('play_guide_version');
            $table->timestamp('play_guide_generated_at')->nullable()->after('play_guide_model');
            $table->text('play_guide_error')->nullable()->after('play_guide_generated_at');
        });

        DB::table('characters')->update([
            'play_guide_status' => DB::raw("CASE WHEN play_guide IS NOT NULL AND TRIM(play_guide) <> '' THEN 'manual' ELSE 'pending' END"),
        ]);

        Schema::table('characters', function (Blueprint $table): void {
            $table->index(['play_guide_status', 'id'], 'characters_play_guide_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            $table->dropIndex('characters_play_guide_status_idx');
            $table->dropColumn([
                'play_guide_status',
                'play_guide_version',
                'play_guide_model',
                'play_guide_generated_at',
                'play_guide_error',
            ]);
        });
    }
};
