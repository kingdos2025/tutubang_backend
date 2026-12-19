<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('world_books', function (Blueprint $table): void {
            $table->string('cover_url', 512)->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('world_books', function (Blueprint $table): void {
            $table->dropColumn('cover_url');
        });
    }
};
