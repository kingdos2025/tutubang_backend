<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MembershipPlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'duration_days' => $this->duration_days,
            'price' => $this->price,
            'currency' => $this->currency,
            'bonus_diamonds' => $this->bonus_diamonds,
            'total_diamonds' => $this->total_diamonds,
            'daily_coins' => $this->daily_coins,
            'bonus_percent' => $this->bonus_percent,
            'hot' => (bool) $this->hot,
            'features' => $this->features,
            'status' => $this->status,
        ];
    }
}
