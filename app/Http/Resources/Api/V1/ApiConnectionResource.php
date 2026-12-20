<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ApiConnectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'name' => $this->name,
            'provider' => $this->provider,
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
            'has_api_key' => ! empty($this->api_key_encrypted),
            'organization_id' => $this->organization_id,
            'reverse_proxy' => (bool) $this->reverse_proxy,
            'headers' => $this->headers,
            'options' => $this->options,
            'status' => $this->status,
            'priority' => $this->priority,
            'last_tested_at' => optional($this->last_tested_at)->toISOString(),
            'test_error' => $this->test_error,
            'created_at' => optional($this->created_at)->toISOString(),
        ];
    }
}
