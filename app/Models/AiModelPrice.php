<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiModelPrice extends Model
{
    protected $table = 'ai_model_prices';

    protected $guarded = [];

    protected $casts = [
        'input_price' => 'float',
        'output_price' => 'float',
        'cache_read_price' => 'float',
        'cache_write_price' => 'float',
        'unit_price' => 'float',
        'unit_seconds' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * 把模型连接上的计费字段同步到结算价格表。
     * 这是模型管理表单的持久化出口：计费不再单独维护，改价只需编辑模型连接。
     */
    public static function syncFromConnection(ApiConnection $connection): void
    {
        $type = in_array($connection->model_type, ApiConnection::MODEL_TYPES, true)
            ? $connection->model_type
            : ApiConnection::TYPE_CHAT;
        $model = trim((string) ($connection->default_model ?? ''));
        if ($model === '') {
            $model = match ($type) {
                ApiConnection::TYPE_IMAGE => ApiConnection::IMAGE_DEFAULT_MODEL,
                ApiConnection::TYPE_TTS => ApiConnection::TTS_DEFAULT_MODEL,
                default => 'gpt-4o-mini',
            };
        }

        // 连接改了类型或默认模型时，清掉旧模型的价格代理，避免残留可调用价格
        static::query()
            ->where('api_connection_id', $connection->id)
            ->where(function ($query) use ($type, $model): void {
                $query->where('model_type', '!=', $type)->orWhere('model', '!=', $model);
            })
            ->delete();

        $billingEnabled = (bool) ($connection->billing_enabled ?? true) && $connection->status === 'active';
        if ($type === ApiConnection::TYPE_CHAT) {
            $priceReady = (float) $connection->input_price > 0 && (float) $connection->output_price > 0;
        } else {
            $priceReady = (float) $connection->unit_price > 0
                && ($type !== ApiConnection::TYPE_TTS || (int) ($connection->unit_seconds ?? 1) >= 1);
        }

        if (! $billingEnabled || ! $priceReady) {
            static::query()
                ->where('api_connection_id', $connection->id)
                ->update(['is_active' => false, 'updated_at' => now()]);

            return;
        }

        $number = static function ($value): ?float {
            if ($value === null || $value === '') {
                return null;
            }

            return is_numeric($value) ? (float) $value : null;
        };
        $chat = $type === ApiConnection::TYPE_CHAT;
        $fields = [
            'api_connection_id' => $connection->id,
            'provider' => $connection->provider,
            'is_active' => true,
            'input_price' => $chat ? $number($connection->input_price) : null,
            'output_price' => $chat ? $number($connection->output_price) : null,
            'cache_read_price' => $chat ? $number($connection->cache_read_price) : null,
            'cache_write_price' => $chat ? $number($connection->cache_write_price) : null,
            'unit_price' => $chat ? null : $number($connection->unit_price),
            'unit_seconds' => $type === ApiConnection::TYPE_TTS
                ? max(1, (int) ($connection->unit_seconds ?: 1))
                : 1,
        ];

        $existing = static::query()
            ->where('model_type', $type)
            ->where('model', $model)
            ->first();
        if ($existing) {
            $existing->fill($fields)->save();

            return;
        }

        static::query()->create($fields + [
            'model_type' => $type,
            'model' => $model,
        ]);
    }

    public static function deactivateForConnection(int $connectionId): void
    {
        static::query()
            ->where('api_connection_id', $connectionId)
            ->update(['is_active' => false, 'updated_at' => now()]);
    }
}
