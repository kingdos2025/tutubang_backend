<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ChatMessageCreated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $sessionId,
        public int $userId,
        public array $message,
        public ?int $tenantId = null,
    ) {}

    public function broadcastOn(): Channel
    {
        if ($this->tenantId) {
            return new PrivateChannel('chat.'.$this->sessionId);
        }

        return new PrivateChannel('chat.'.$this->sessionId);
    }

    public function broadcastAs(): string
    {
        return 'chat.message.created';
    }

    public function broadcastWith(): array
    {
        return [
            'session_id' => $this->sessionId,
            'user_id' => $this->userId,
            'message' => $this->message,
            'occurred_at' => now()->toISOString(),
        ];
    }
}
