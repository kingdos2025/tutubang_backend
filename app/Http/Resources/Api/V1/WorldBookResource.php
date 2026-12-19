<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorldBookResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'creator_id' => $this->creator_id,
            'name' => $this->name,
            'description' => $this->description,
            'cover_url' => $this->cover_url,
            'spec' => $this->spec,
            'spec_version' => $this->spec_version,
            'settings' => $this->settings,
            'is_public' => (bool) $this->is_public,
            'status' => $this->status,
            'entries' => $this->whenLoaded('entries', fn () => $this->entries->map(fn ($entry) => [
                'id' => $entry->id,
                'uid' => $entry->uid,
                'content' => $entry->content,
                'comment' => $entry->comment,
                'keys' => $entry->keys,
                'keysecondary' => $entry->keysecondary,
                'constant' => (bool) $entry->constant,
                'selective' => (bool) $entry->selective,
                'depth' => $entry->depth,
                'probability' => $entry->probability,
                'sort_order' => $entry->sort_order,
            ])),
            'created_at' => optional($this->created_at)->toISOString(),
        ];
    }
}
