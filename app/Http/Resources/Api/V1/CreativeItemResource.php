<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CreativeItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $url = null;
        if ($this->file) {
            $url = $this->artifact_type === 'audio'
                ? '/api/v1/media/voices/'.$this->file
                : '/api/v1/media/images/'.$this->file;
        }

        return [
            'id' => $this->id,
            'run_id' => $this->creative_run_id,
            'type' => $this->type,
            'position' => $this->position,
            'page_index' => $this->page_index,
            'title' => $this->title,
            'status' => $this->status,
            'spec' => $this->spec ?: [],
            'prompt' => $this->prompt,
            'negative' => $this->negative,
            'aspect_ratio' => $this->aspect_ratio,
            'artifact_type' => $this->artifact_type,
            'file' => $this->file,
            'url' => $url,
            'error' => $this->error,
            'billed_points' => $this->billed_points,
            'created_at' => optional($this->created_at)->toISOString(),
            'started_at' => optional($this->started_at)->toISOString(),
            'finished_at' => optional($this->finished_at)->toISOString(),
        ];
    }
}
