<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ChatMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'session_id' => $this->session_id,
            'role' => $this->role,
            'content' => $this->content,
            'reasoning_content' => $this->reasoning_content,
            'swipes' => $this->swipes,
            'active_swipe' => $this->active_swipe,
            'tokens' => $this->tokens,
            'model' => $this->model,
            'provider' => $this->provider,
            'latency_ms' => $this->latency_ms,
            'status' => $this->status,
            'error' => $this->error,
            'meta' => $this->meta,
            'mvu' => is_array($this->meta) && is_array($this->meta['mvu'] ?? null) ? $this->meta['mvu'] : null,
            'creations' => $this->whenLoaded(
                'creations',
                fn () => MessageCreationResource::collection($this->creations)->resolve($request),
            ),
            'created_at' => optional($this->created_at)->toISOString(),
        ];
    }
}
