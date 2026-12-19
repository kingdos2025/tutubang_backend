<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('characters', 'lead')) {
            return;
        }

        Schema::table('characters', function (Blueprint $table) {
            // 角色向性：female / male / other，供发现页「老公」等分类筛选
            $table->string('lead', 16)->default('female')->after('nsfw');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('characters', 'lead')) {
            Schema::table('characters', function (Blueprint $table) {
                $table->dropColumn('lead');
            });
        }
    }
};
