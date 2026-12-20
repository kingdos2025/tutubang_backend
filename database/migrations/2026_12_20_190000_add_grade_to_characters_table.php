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
            // 前端卡片稀有度评级：无评级（null）/ R / SR / SSR / UR。
            $table->string('grade', 16)->nullable()->after('rating');
        });

        // 旧数据原先把 0–5 的 rating 映射为 R/SR/SSR；按同一规则回填一次，保持现有卡片角标不变。
        DB::table('characters')
            ->whereNotNull('rating')
            ->whereNull('grade')
            ->orderBy('id')
            ->chunkById(200, function ($characters): void {
                foreach ($characters as $character) {
                    $rating = (float) $character->rating;
                    $grade = $rating >= 4.7 ? 'SSR' : ($rating >= 4.0 ? 'SR' : 'R');
                    DB::table('characters')
                        ->where('id', $character->id)
                        ->update(['grade' => $grade]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            $table->dropColumn('grade');
        });
    }
};
