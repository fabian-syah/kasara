<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TvDashboardUpdated implements ShouldBroadcastAfterCommit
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
            new Channel('tv-dashboard'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'tv.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'business_date' => $this->businessDate,
            'branch_id' => $this->branchId,
            'reason' => $this->reason,
            'updated_at' => now()->setTimezone('Asia/Jakarta')->toIso8601String(),
        ];
    }
}
