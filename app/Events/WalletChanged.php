<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class WalletChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $userId,
        public string $asset,
        public int $balance,
        public int $delta,
        public string $reason,
        public ?int $tenantId = null,
    ) {}

    public function broadcastOn(): Channel
    {
        return new PrivateChannel('user.'.$this->userId);
    }

    public function broadcastAs(): string
    {
        return 'wallet.changed';
    }

    public function broadcastWith(): array
    {
        return [
            'user_id' => $this->userId,
            'asset' => $this->asset,
            'balance' => $this->balance,
            'delta' => $this->delta,
            'reason' => $this->reason,
            'occurred_at' => now()->toISOString(),
        ];
    }
}
