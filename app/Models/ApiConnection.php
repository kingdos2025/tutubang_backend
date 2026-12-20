<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class ApiConnection extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    public const TYPE_CHAT = 'chat';

    public const TYPE_IMAGE = 'image';

    public const TYPE_TTS = 'tts';

    public const MODEL_TYPES = [
        self::TYPE_CHAT,
        self::TYPE_IMAGE,
        self::TYPE_TTS,
    ];

    public const PROVIDER_MINIMAX = 'minimax';

    public const PROVIDER_OPENCODE = 'opencode';

    /** 生图 / TTS 管理台目前仅开放 MiniMax 多模态接口 */
    public const MEDIA_PROVIDERS = [
        self::PROVIDER_MINIMAX,
    ];

    public const MINIMAX_MEDIA_BASE_URL = 'https://api.minimaxi.com';

    public const IMAGE_DEFAULT_MODEL = 'image-01';

    public const TTS_DEFAULT_MODEL = 'speech-2.8-hd';

    /**
     * OpenCode Console 的 OpenAI 兼容网关（Chat Completions 根地址）。
     * 注意：OpenCode 的免费模型仅限其官方客户端调用，外部应用需使用可用的付费模型。
     */
    public const OPENCODE_BASE_URL = 'https://opencode.ai/inference/openai/v1';

    public const OPENCODE_DEFAULT_MODEL = 'minimax-m3';

    protected $table = 'api_connections';

    protected $guarded = [];

    protected $attributes = [
        'model_type' => self::TYPE_CHAT,
        'unit_seconds' => 1,
        'billing_enabled' => true,
    ];

    protected $casts = [
        'headers' => 'array',
        'options' => 'array',
        'reverse_proxy' => 'bool',
        'api_key_encrypted' => 'encrypted',
        'proxy_password_encrypted' => 'encrypted',
        'last_tested_at' => 'datetime',
        'input_price' => 'float',
        'output_price' => 'float',
        'cache_read_price' => 'float',
        'cache_write_price' => 'float',
        'unit_price' => 'float',
        'unit_seconds' => 'integer',
        'billing_enabled' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (ApiConnection $connection): void {
            $type = $connection->model_type ?: self::TYPE_CHAT;
            $connection->model_type = $type;

            if (in_array($type, [self::TYPE_IMAGE, self::TYPE_TTS], true)) {
                if (! in_array($connection->provider, self::MEDIA_PROVIDERS, true)) {
                    throw ValidationException::withMessages([
                        'provider' => ['生图模型和 TTS 模型当前仅支持 MiniMax 服务商。'],
                    ]);
                }

                if (blank($connection->base_url)) {
                    $connection->base_url = self::MINIMAX_MEDIA_BASE_URL;
                }

                if (blank($connection->default_model)) {
                    $connection->default_model = $type === self::TYPE_IMAGE
                        ? self::IMAGE_DEFAULT_MODEL
                        : self::TTS_DEFAULT_MODEL;
                }

                return;
            }

            if ($connection->provider !== self::PROVIDER_OPENCODE) {
                return;
            }

            if (blank($connection->base_url)) {
                $connection->base_url = self::OPENCODE_BASE_URL;
            }

            if (blank($connection->default_model)) {
                $connection->default_model = self::OPENCODE_DEFAULT_MODEL;
            }
        });

        // 模型价格直接挂在模型连接（对话 / 生图 / TTS）上；保存后同步到结算价格表
        static::saved(function (ApiConnection $connection): void {
            AiModelPrice::syncFromConnection($connection);
        });

        static::deleted(function (ApiConnection $connection): void {
            AiModelPrice::deactivateForConnection((int) $connection->id);
        });
    }

    public function scopeOfType($query, string $type)
    {
        return $query->where('model_type', $type);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function presets()
    {
        return $this->hasMany(ModelPreset::class);
    }
}
