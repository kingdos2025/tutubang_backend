<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 可被用户选择的模型条目（沿用 api_connections 表与类名，兼容历史外键）。
 *
 * 服务商账户、API Key、各类型的 Base URL 已迁移到 api_providers；
 * 这里只保留具体模型的类型、上游模型 ID、售价与启停状态。
 */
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

    public const PROVIDER_RBQ = 'rbq';

    public const MINIMAX_MEDIA_BASE_URL = 'https://api.minimaxi.com';

    public const IMAGE_DEFAULT_MODEL = 'image-01';

    public const TTS_DEFAULT_MODEL = 'speech-2.8-hd';

    public const OPENCODE_BASE_URL = 'https://opencode.ai/inference/openai/v1';

    public const OPENCODE_DEFAULT_MODEL = 'minimax-m3';

    protected $table = 'api_connections';

    protected $guarded = [];

    protected $hidden = [
        'api_key_encrypted',
        'proxy_password_encrypted',
    ];

    protected $attributes = [
        'model_type' => self::TYPE_CHAT,
        'unit_seconds' => 1,
        'billing_enabled' => true,
    ];

    protected $casts = [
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
        // 模型价格直接挂在模型条目上；保存后同步到结算价格表。
        static::saved(function (ApiConnection $connection): void {
            AiModelPrice::syncFromConnection($connection);
        });

        static::deleted(function (ApiConnection $connection): void {
            AiModelPrice::deactivateForConnection((int) $connection->id);
        });
    }

    /** 所属服务商账户（Base URL、API Key、协议适配器均从这里读取）。 */
    public function apiProvider(): BelongsTo
    {
        return $this->belongsTo(ApiProvider::class, 'api_provider_id');
    }

    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('model_type', $type);
    }

    /** 仅返回所属服务商也在启用的模型条目。 */
    public function scopeWithActiveProvider(Builder $query): Builder
    {
        return $query->whereHas('apiProvider', function (Builder $provider): void {
            $provider->where('status', 'active');
        });
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function presets()
    {
        return $this->hasMany(ModelPreset::class);
    }

    /* ------------------------------------------------------------------
     * 只读兼容访问器：历史调用点仍可读取 $model->provider / base_url /
     * api_key_encrypted 等，但实际数据只存在 api_providers。
     * ------------------------------------------------------------------ */

    public function getProviderAttribute(): ?string
    {
        return $this->apiProvider?->driver;
    }

    public function getProviderNameAttribute(): ?string
    {
        return $this->apiProvider?->name;
    }

    public function getBaseUrlAttribute(): ?string
    {
        return $this->apiProvider?->baseUrlFor((string) ($this->model_type ?: self::TYPE_CHAT));
    }

    public function getApiKeyEncryptedAttribute(): string
    {
        // ApiProvider 的 encrypted cast 在这里已解密；仅用于服务端发往上游。
        return trim((string) ($this->apiProvider?->api_key_encrypted ?? ''));
    }

    public function getHeadersAttribute(): ?array
    {
        return $this->apiProvider?->headers;
    }

    public function getOptionsAttribute(): ?array
    {
        return $this->apiProvider?->options;
    }

    public function getOrganizationIdAttribute(): ?string
    {
        return $this->apiProvider?->organization_id;
    }

    public function getReverseProxyAttribute(): bool
    {
        return (bool) ($this->apiProvider?->reverse_proxy ?? false);
    }

    public function getProxyPasswordEncryptedAttribute(): ?string
    {
        return $this->apiProvider?->proxy_password_encrypted;
    }

    public function getLastTestedAtAttribute()
    {
        return $this->apiProvider?->last_tested_at;
    }

    public function getTestErrorAttribute(): ?string
    {
        return $this->apiProvider?->test_error;
    }
}
