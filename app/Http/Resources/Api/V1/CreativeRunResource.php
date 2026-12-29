<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CreativeRunResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'session_id' => $this->chat_session_id,
            'message_id' => $this->chat_message_id,
            'type' => $this->type,
            'status' => $this->status,
            'params' => $this->params ?: [],
            'result' => $this->result ?: null,
            'error' => $this->error,
            'total_items' => $this->total_items,
            'completed_items' => $this->completed_items,
            'failed_items' => $this->failed_items,
            'last_event_seq' => $this->next_event_seq,
            'provider' => $this->provider,
            'model' => $this->model,
            'created_at' => optional($this->created_at)->toISOString(),
            'started_at' => optional($this->started_at)->toISOString(),
            'finished_at' => optional($this->finished_at)->toISOString(),
            'items' => $this->whenLoaded(
                'items',
                fn () => CreativeItemResource::collection($this->items)->resolve($request),
                [],
            ),
        ];
    }
}
