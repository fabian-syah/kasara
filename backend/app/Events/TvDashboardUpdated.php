<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TvDashboardUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public string $businessDate,
        public ?int $branchId = null,
        public string $reason = 'transaction_committed'
    ) {
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('tv-dashboard'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'tv.updated';
    }

    public function broadcastWith(): array
    {
        // Signal-only payload: clients refetch revenue data via authenticated TV API.
        return [
            'reason' => $this->reason,
            'updated_at' => now()->setTimezone('Asia/Jakarta')->toIso8601String(),
        ];
    }
}
