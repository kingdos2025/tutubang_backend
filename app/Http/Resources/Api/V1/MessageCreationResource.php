<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MessageCreationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'session_id' => $this->chat_session_id,
            'message_id' => $this->chat_message_id,
            'type' => $this->type,
            'status' => $this->status,
            'source_text' => $this->source_text,
            'params' => $this->params ?: [],
            'result' => $this->result ?: [],
            'provider' => $this->provider,
            'model' => $this->model,
            'error' => $this->error,
            'latency_ms' => $this->latency_ms,
            'created_at' => optional($this->created_at)->toISOString(),
            'updated_at' => optional($this->updated_at)->toISOString(),
        ];
    }
}
