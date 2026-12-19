<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ResourceChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public string $resource,
        public string $action,
        public array $payload,
        public ?int $tenantId = null,
        public ?int $userId = null,
    ) {}

    public function broadcastOn(): Channel
    {
        if ($this->tenantId) {
            return new PrivateChannel('tenant.'.$this->tenantId);
        }

        return new PrivateChannel('platform');
    }

    public function broadcastAs(): string
    {
        return 'resource.changed';
    }

    public function broadcastWith(): array
    {
        return [
            'resource' => $this->resource,
            'action' => $this->action,
            'payload' => $this->payload,
            'user_id' => $this->userId,
            'occurred_at' => now()->toISOString(),
        ];
    }
}
