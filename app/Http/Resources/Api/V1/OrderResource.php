<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_no' => $this->order_no,
            'user_id' => $this->user_id,
            'plan_id' => $this->plan_id,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'payment_channel_id' => $this->payment_channel_id,
            'paid_at' => optional($this->paid_at)->toISOString(),
            'expired_at' => optional($this->expired_at)->toISOString(),
            'meta' => $this->meta ?: [],
            'plan' => $this->whenLoaded('plan', fn () => [
                'id' => $this->plan->id,
                'code' => $this->plan->code,
                'name' => $this->plan->name,
                'duration_days' => $this->plan->duration_days,
                'bonus_diamonds' => $this->plan->bonus_diamonds,
                'total_diamonds' => $this->plan->total_diamonds,
            ]),
            'created_at' => optional($this->created_at)->toISOString(),
        ];
    }
}
