<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 模型计费并入模型管理：
     * - api_connections 直接保存各模型的计费价（对话：输入/输出 token；生图：每张；TTS：每 N 秒）；
     * - ai_model_prices 继续作为结算用的价格表，由模型连接保存时同步（历史计费记录保留 pricing_snapshot）。
     */
    public function up(): void
    {
        if (Schema::hasTable('api_connections')) {
            Schema::table('api_connections', function (Blueprint $table): void {
                if (! Schema::hasColumn('api_connections', 'input_price')) {
                    $table->decimal('input_price', 16, 6)->nullable()->after('default_model');
                }
                if (! Schema::hasColumn('api_connections', 'output_price')) {
                    $table->decimal('output_price', 16, 6)->nullable()->after('input_price');
                }
                if (! Schema::hasColumn('api_connections', 'cache_read_price')) {
                    $table->decimal('cache_read_price', 16, 6)->nullable()->after('output_price');
                }
                if (! Schema::hasColumn('api_connections', 'cache_write_price')) {
                    $table->decimal('cache_write_price', 16, 6)->nullable()->after('cache_read_price');
                }
                if (! Schema::hasColumn('api_connections', 'unit_price')) {
                    $table->decimal('unit_price', 16, 6)->nullable()->after('cache_write_price');
                }
                if (! Schema::hasColumn('api_connections', 'unit_seconds')) {
                    $table->unsignedInteger('unit_seconds')->default(1)->after('unit_price');
                }
                if (! Schema::hasColumn('api_connections', 'billing_enabled')) {
                    $table->boolean('billing_enabled')->default(true)->after('unit_seconds');
                }
            });
        }

        if (Schema::hasTable('ai_model_prices')) {
            Schema::table('ai_model_prices', function (Blueprint $table): void {
                if (! Schema::hasColumn('ai_model_prices', 'api_connection_id')) {
                    $table->unsignedBigInteger('api_connection_id')->nullable()->after('id')->index();
                }
                if (! Schema::hasColumn('ai_model_prices', 'unit_seconds')) {
                    $table->unsignedInteger('unit_seconds')->default(1)->after('unit_price');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_model_prices')) {
            if (Schema::hasColumn('ai_model_prices', 'api_connection_id')) {
                Schema::table('ai_model_prices', function (Blueprint $table): void {
                    $table->dropIndex(['api_connection_id']);
                });
            }
            Schema::table('ai_model_prices', function (Blueprint $table): void {
                $columns = array_values(array_filter(
                    ['api_connection_id', 'unit_seconds'],
                    fn (string $column): bool => Schema::hasColumn('ai_model_prices', $column),
                ));
                if ($columns) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('api_connections')) {
            Schema::table('api_connections', function (Blueprint $table): void {
                $columns = array_values(array_filter(
                    ['input_price', 'output_price', 'cache_read_price', 'cache_write_price', 'unit_price', 'unit_seconds', 'billing_enabled'],
                    fn (string $column): bool => Schema::hasColumn('api_connections', $column),
                ));
                if ($columns) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
