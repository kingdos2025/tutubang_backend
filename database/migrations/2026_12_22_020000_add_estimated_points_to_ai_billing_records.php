<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_billing_records') && ! Schema::hasColumn('ai_billing_records', 'estimated_points')) {
            Schema::table('ai_billing_records', function (Blueprint $table): void {
                // 仅作在途调用的预计消耗敞口与审计，不冻结钱包余额/批次
                $table->unsignedBigInteger('estimated_points')->default(0)->after('request_key');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_billing_records') && Schema::hasColumn('ai_billing_records', 'estimated_points')) {
            Schema::table('ai_billing_records', function (Blueprint $table): void {
                $table->dropColumn('estimated_points');
            });
        }
    }
};
