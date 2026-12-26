<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * AI 服务商账户：保存调用入口、加密凭据和连通状态。
 *
 * 具体可售卖的模型及价格在 ApiConnection（api_connections）中维护，
 * 每个模型条目必须引用一个服务商，并只能从该服务商的对应类型目录中选择。
 */
class ApiProvider extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use SoftDeletes;

    public const DRIVER_OPENAI = 'openai';

    public const DRIVER_MINIMAX = 'minimax';

    public const DRIVER_ANTHROPIC = 'anthropic';

    public const DRIVER_GEMINI = 'gemini';

    public const DRIVER_OPENCODE = 'opencode';

    public const DRIVER_RBQ = 'rbq';

    public const DRIVER_CUSTOM = 'custom';

    public const DRIVERS = [
        self::DRIVER_OPENAI,
        self::DRIVER_MINIMAX,
        self::DRIVER_ANTHROPIC,
        self::DRIVER_GEMINI,
        self::DRIVER_OPENCODE,
        self::DRIVER_RBQ,
        self::DRIVER_CUSTOM,
    ];

    public const OPENCODE_DEFAULT_BASE_URL = 'https://opencode.ai/inference/openai/v1';

    protected $table = 'api_providers';

    protected $guarded = [];

    protected $hidden = [
        'api_key_encrypted',
        'proxy_password_encrypted',
    ];

    protected $casts = [
        'headers' => 'array',
        'options' => 'array',
        'reverse_proxy' => 'bool',
        'api_key_encrypted' => 'encrypted',
        'proxy_password_encrypted' => 'encrypted',
        'last_tested_at' => 'datetime',
    ];

    /** 从该服务商添加的模型条目（api_connections）。 */
    public function models(): HasMany
    {
        return $this->hasMany(ApiConnection::class, 'api_provider_id');
    }

    /** 该服务商可供添加的上游模型目录（按 chat / image / tts 分型）。 */
    public function catalog(): HasMany
    {
        return $this->hasMany(ApiProviderModel::class, 'api_provider_id');
    }

    /**
     * 某个模型类型实际使用的 API Base URL。
     * 例如 RBQ 对话用 /v1，而生图和语音共用服务商根地址。
     */
    public function baseUrlFor(string $modelType): ?string
    {
        $column = match ($modelType) {
            ApiConnection::TYPE_CHAT => 'chat_base_url',
            ApiConnection::TYPE_IMAGE => 'image_base_url',
            ApiConnection::TYPE_TTS => 'tts_base_url',
            default => null,
        };
        $value = $column ? ($this->{$column} ?: $this->base_url) : $this->base_url;
        $value = trim((string) $value);

        return $value === '' ? null : rtrim($value, '/');
    }

    public function hasApiKey(): bool
    {
        return trim((string) $this->api_key_encrypted) !== '';
    }
}
