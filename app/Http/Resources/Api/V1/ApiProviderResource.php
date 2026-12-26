<?php

namespace App\Http\Resources\Api\V1;

use App\Models\ApiConnection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 服务商账户输出。API Key / 代理密码永不返回，只暴露是否已配置。
 *
 * @property-read \App\Models\ApiProvider $resource
 */
class ApiProviderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $catalog = $this->catalog;
        $grouped = [];
        foreach (ApiConnection::MODEL_TYPES as $type) {
            $grouped[$type] = $catalog
                ->where('model_type', $type)
                ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                ->values()
                ->map(fn ($model) => (new ApiProviderModelResource($model))->resolve($request))
                ->all();
        }

        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'name' => $this->name,
            'driver' => $this->driver,
            'base_url' => $this->base_url,
            'chat_base_url' => $this->chat_base_url,
            'image_base_url' => $this->image_base_url,
            'tts_base_url' => $this->tts_base_url,
            'status' => $this->status,
            'has_api_key' => $this->hasApiKey(),
            'has_proxy_password' => trim((string) $this->proxy_password_encrypted) !== '',
            'organization_id' => $this->organization_id,
            'reverse_proxy' => (bool) $this->reverse_proxy,
            'headers' => $this->headers,
            'options' => $this->options,
            'last_tested_at' => optional($this->last_tested_at)->toISOString(),
            'test_error' => $this->test_error,
            'models' => $grouped,
            'chat_models' => array_column($grouped[ApiConnection::TYPE_CHAT], 'model_id'),
            'image_models' => array_column($grouped[ApiConnection::TYPE_IMAGE], 'model_id'),
            'tts_models' => array_column($grouped[ApiConnection::TYPE_TTS], 'model_id'),
            'models_count' => [
                ApiConnection::TYPE_CHAT => count($grouped[ApiConnection::TYPE_CHAT]),
                ApiConnection::TYPE_IMAGE => count($grouped[ApiConnection::TYPE_IMAGE]),
                ApiConnection::TYPE_TTS => count($grouped[ApiConnection::TYPE_TTS]),
            ],
            'created_at' => optional($this->created_at)->toISOString(),
            'updated_at' => optional($this->updated_at)->toISOString(),
        ];
    }
}
