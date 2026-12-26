<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 服务商提供的一种上游模型。
 *
 * model_type 明确区分 chat（对话）/ image（图片）/ tts（语音）；
 * 同一个模型 ID 在不同类型下互不混用。
 */
class ApiProviderModel extends Model
{
    protected $table = 'api_provider_models';

    protected $guarded = [];

    protected $casts = [
        'metadata' => 'array',
        'is_available' => 'bool',
        'sort_order' => 'integer',
    ];

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ApiProvider::class, 'api_provider_id');
    }
}
