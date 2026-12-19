<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ApiConnection extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    public const PROVIDER_OPENCODE = 'opencode';

    /**
     * OpenCode Console 的 OpenAI 兼容网关（Chat Completions 根地址）。
     * 注意：OpenCode 的免费模型仅限其官方客户端调用，外部应用需使用可用的付费模型。
     */
    public const OPENCODE_BASE_URL = 'https://opencode.ai/inference/openai/v1';

    public const OPENCODE_DEFAULT_MODEL = 'minimax-m3';

    protected $table = 'api_connections';

    protected $guarded = [];

    protected $casts = [
        'headers' => 'array',
        'options' => 'array',
        'reverse_proxy' => 'bool',
        'api_key_encrypted' => 'encrypted',
        'proxy_password_encrypted' => 'encrypted',
        'last_tested_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (ApiConnection $connection): void {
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
