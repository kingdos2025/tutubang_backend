<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 历史数据迁移：补充 MiniMax DeepSeek-Flash 对话条目及初始价格。
 *
 * 此迁移早于服务商表拆分，因此只使用当时的原始表字段，不依赖会继续演进的 Eloquent 模型，
 * 保证全新环境按顺序 migrate 时仍然可执行。
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('api_connections')
            ->where('model_type', 'chat')
            ->where('default_model', 'DeepSeek-Flash')
            ->whereNull('deleted_at')
            ->exists();
        if ($exists) {
            return;
        }

        $source = DB::table('api_connections')
            ->where('model_type', 'chat')
            ->where('provider', 'minimax')
            ->where('status', 'active')
            ->whereNotNull('api_key_encrypted')
            ->orderBy('priority')
            ->orderBy('id')
            ->first();
        if (! $source) {
            return;
        }

        $now = now();
        $id = DB::table('api_connections')->insertGetId([
            'tenant_id' => $source->tenant_id,
            'name' => 'MiniMax DeepSeek',
            'provider' => 'minimax',
            'model_type' => 'chat',
            'base_url' => $source->base_url ?: 'https://api.minimaxi.com/v1',
            'default_model' => 'DeepSeek-Flash',
            'api_key_encrypted' => $source->api_key_encrypted,
            'organization_id' => $source->organization_id,
            'reverse_proxy' => (bool) $source->reverse_proxy,
            'proxy_password_encrypted' => $source->proxy_password_encrypted,
            'headers' => $source->headers,
            'options' => $source->options,
            'status' => 'active',
            'priority' => $source->priority ?: 100,
            'created_by' => $source->created_by,
            // MiniMax 国际站 DeepSeek-Flash 高峰官方价（峰值时段），可按需在后台调整。
            'input_price' => 0.30,
            'output_price' => 1.20,
            'cache_read_price' => 0.006,
            'cache_write_price' => null,
            'unit_price' => null,
            'unit_seconds' => 1,
            'billing_enabled' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 与 ApiConnection saved → AiModelPrice::syncFromConnection 当时的结果保持一致。
        DB::table('ai_model_prices')->insert([
            'api_connection_id' => $id,
            'model_type' => 'chat',
            'model' => 'DeepSeek-Flash',
            'provider' => 'minimax',
            'is_active' => 1,
            'input_price' => 0.30,
            'output_price' => 1.20,
            'cache_read_price' => 0.006,
            'cache_write_price' => null,
            'unit_price' => null,
            'unit_seconds' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        $ids = DB::table('api_connections')
            ->where('name', 'MiniMax DeepSeek')
            ->where('default_model', 'DeepSeek-Flash')
            ->pluck('id')
            ->all();
        if ($ids === []) {
            return;
        }
        DB::table('ai_model_prices')->whereIn('api_connection_id', $ids)->delete();
        DB::table('api_connections')->whereIn('id', $ids)->delete();
    }
};
