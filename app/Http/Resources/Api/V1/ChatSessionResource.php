<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ChatSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'user_id' => $this->user_id,
            'character_id' => $this->character_id,
            'preset_id' => $this->preset_id,
            'api_connection_id' => $this->api_connection_id,
            'title' => $this->title,
            'world_book_ids' => $this->world_book_ids,
            'context' => $this->context ?: [],
            'status' => $this->status,
            'message_count' => $this->message_count,
            'total_tokens' => $this->total_tokens,
            'total_cost' => $this->total_cost,
            'last_message_at' => optional($this->last_message_at)->toISOString(),
            'character' => $this->whenLoaded('character', fn () => [
                'id' => $this->character->id,
                'name' => $this->character->name,
                'avatar_url' => $this->character->avatar_url,
                'cover_url' => $this->character->cover_url,
            ]),
            'created_at' => optional($this->created_at)->toISOString(),
        ];
    }
}
