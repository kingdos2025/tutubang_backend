<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TaskCompleted implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $userId,
        public int $taskId,
        public string $title,
        public string $asset,
        public int $amount,
        public ?int $tenantId = null,
    ) {}

    public function broadcastOn(): Channel
    {
        return new PrivateChannel('user.'.$this->userId);
    }

    public function broadcastAs(): string
    {
        return 'task.completed';
    }

    public function broadcastWith(): array
    {
        return [
            'user_id' => $this->userId,
            'task_id' => $this->taskId,
            'title' => $this->title,
            'reward' => ['asset' => $this->asset, 'amount' => $this->amount],
            'occurred_at' => now()->toISOString(),
        ];
    }
}
