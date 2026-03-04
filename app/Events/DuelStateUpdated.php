<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DuelStateUpdated implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * @param array<string, mixed>|null $duelPayload
     */
    public function __construct(
        public readonly int $userId,
        public readonly ?array $duelPayload
    ) {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel("duel.user.{$this->userId}")];
    }

    public function broadcastAs(): string
    {
        return 'duel.state';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'duel_id' => $this->duelPayload['id'] ?? null,
            'status' => $this->duelPayload['status'] ?? null,
            'server_time' => now()->toIso8601String(),
            'data' => $this->duelPayload,
        ];
    }
}
