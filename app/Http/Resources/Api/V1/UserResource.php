<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'avatar' => $this->avatar,
            'role' => $this->role,
            'status' => $this->status,
            'tenant_id' => $this->tenant_id,
            'level' => $this->level,
            'level_name' => $this->level_name,
            'level_progress' => $this->level_progress,
            'diamonds' => $this->diamonds,
            'coins' => $this->coins,
            'vip_until' => optional($this->vip_until)->toISOString(),
            'invite_code' => $this->invite_code,
            'preferences' => $this->preferences,
            'profile' => $this->whenLoaded('profile', fn () => [
                'display_name' => $this->profile->display_name,
                'bio' => $this->profile->bio,
                'gender' => $this->profile->gender,
                'social_links' => $this->profile->social_links,
            ]),
            'wallet' => $this->whenLoaded('wallet', fn () => [
                'diamonds' => $this->wallet->diamonds,
                'coins' => $this->wallet->coins,
                'billing_debt' => (int) ($this->wallet->billing_debt ?? 0),
            ]),
        ];
    }
}
