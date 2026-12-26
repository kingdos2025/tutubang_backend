<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read int $id
 * @property-read int $api_provider_id
 * @property-read string $model_type
 * @property-read string $model_id
 */
class ApiProviderModelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'api_provider_id' => $this->api_provider_id,
            'model_type' => $this->model_type,
            'model_id' => $this->model_id,
            'label' => $this->label,
            'metadata' => $this->metadata,
            'is_available' => (bool) $this->is_available,
            'sort_order' => (int) $this->sort_order,
        ];
    }
}
