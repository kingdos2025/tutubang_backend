<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaskResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'group' => $this->group_name,
            'title' => $this->title,
            'description' => $this->description,
            'period' => $this->period,
            'trigger_type' => $this->trigger_type,
            'target_value' => $this->target_value,
            'reward_asset' => $this->reward_asset,
            'reward_amount' => $this->reward_amount,
            'vip_only' => (bool) $this->vip_only,
            'sort_order' => $this->sort_order,
            'progress' => $this->whenLoaded('userTasks', fn () => $this->userTasks->map(fn ($ut) => [
                'period_key' => $ut->period_key,
                'progress' => $ut->progress,
                'status' => $ut->status,
                'claimed_at' => optional($ut->claimed_at)->toISOString(),
            ])),
            'current_progress' => $this->whenLoaded('userTasks', function () {
                $key = app(\App\Services\TaskProgressService::class)->periodKey($this->resource);
                $ut = $this->userTasks->firstWhere('period_key', $key);

                return $ut ? [
                    'period_key' => $ut->period_key,
                    'progress' => $ut->progress,
                    'target_value' => $ut->target_value,
                    'status' => $ut->status,
                    'claimed_at' => optional($ut->claimed_at)->toISOString(),
                ] : null;
            }),
        ];
    }
}
