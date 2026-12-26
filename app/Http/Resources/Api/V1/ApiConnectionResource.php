<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ApiConnectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $provider = $this->apiProvider;

        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'name' => $this->name,
            'api_provider_id' => $this->api_provider_id,
            // provider 保持服务商驱动标识（minimax / rbq / custom…），只读派生。
            'provider' => $provider?->driver,
            'provider_name' => $provider?->name,
            'provider_status' => $provider?->status,
            'api_provider' => $provider ? [
                'id' => $provider->id,
                'name' => $provider->name,
                'driver' => $provider->driver,
                'status' => $provider->status,
                'has_api_key' => $provider->hasApiKey(),
            ] : null,
            'model_type' => $this->model_type ?: 'chat',
            'base_url' => $this->base_url,
            'default_model' => $this->default_model,
            'input_price' => $this->input_price,
            'output_price' => $this->output_price,
            'cache_read_price' => $this->cache_read_price,
            'cache_write_price' => $this->cache_write_price,
            'unit_price' => $this->unit_price,
            'unit_seconds' => (int) ($this->unit_seconds ?: 1),
            'billing_enabled' => (bool) ($this->billing_enabled ?? true),
            'has_api_key' => (bool) ($provider?->hasApiKey()),
            'status' => $this->status,
            'priority' => $this->priority,
            'created_at' => optional($this->created_at)->toISOString(),
            'updated_at' => optional($this->updated_at)->toISOString(),
        ];
    }
}
