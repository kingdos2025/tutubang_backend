<?php

use App\Models\AiModelPrice;
use App\Models\ApiConnection;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * 在 MiniMax 对话服务商下补充 DeepSeek-Flash（DeepSeek V4.1 Flash）。
     * 复用现役 MiniMax 对话连接的加密 API Key 与接口地址，独立模型连接便于单独配置计费价。
     */
    public function up(): void
    {
        $exists = ApiConnection::query()
            ->where('model_type', ApiConnection::TYPE_CHAT)
            ->where('default_model', 'DeepSeek-Flash')
            ->whereNull('deleted_at')
            ->exists();
        if ($exists) {
            return;
        }

        $source = ApiConnection::query()
            ->where('model_type', ApiConnection::TYPE_CHAT)
            ->where('provider', ApiConnection::PROVIDER_MINIMAX)
            ->where('status', 'active')
            ->whereNotNull('api_key_encrypted')
            ->orderBy('priority')
            ->orderBy('id')
            ->first();
        if (! $source) {
            return;
        }

        $connection = new ApiConnection;
        $connection->fill([
            'tenant_id' => $source->tenant_id,
            'name' => 'MiniMax DeepSeek',
            'provider' => ApiConnection::PROVIDER_MINIMAX,
            'model_type' => ApiConnection::TYPE_CHAT,
            'base_url' => $source->base_url ?: 'https://api.minimaxi.com/v1',
            'default_model' => 'DeepSeek-Flash',
            'organization_id' => $source->organization_id,
            'reverse_proxy' => (bool) $source->reverse_proxy,
            'proxy_password_encrypted' => $source->proxy_password_encrypted,
            'headers' => $source->headers,
            'options' => $source->options,
            'status' => 'active',
            'priority' => $source->priority ?: 100,
            'created_by' => $source->created_by,
            // 以下为 MiniMax 国际站 DeepSeek-Flash 高峰官方价（峰值时段），静态单价先按高峰价托管；
            // 空闲时段官方半价，可在「对话模型管理」中调整。
            'input_price' => 0.30,
            'output_price' => 1.20,
            'cache_read_price' => 0.006,
            'cache_write_price' => null,
            'unit_price' => null,
            'unit_seconds' => 1,
            'billing_enabled' => true,
        ]);
        $connection->api_key_encrypted = $source->api_key_encrypted;
        $connection->save();
    }

    public function down(): void
    {
        $connections = ApiConnection::query()
            ->where('name', 'MiniMax DeepSeek')
            ->where('default_model', 'DeepSeek-Flash')
            ->get();
        $ids = $connections->pluck('id')->all();
        foreach ($connections as $connection) {
            $connection->delete();
        }
        if ($ids !== []) {
            AiModelPrice::query()
                ->where('model_type', ApiConnection::TYPE_CHAT)
                ->where('model', 'DeepSeek-Flash')
                ->whereIn('api_connection_id', $ids)
                ->delete();
        }
    }
};
