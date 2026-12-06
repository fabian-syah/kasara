<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DomainDataChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $domain;
    public string $action;
    public array $locations;
    public array $meta;

    /**
     * @param string $domain Domain key e.g. inventory|sales|transfers|stock_opname|audit|balancing|online_shop|ranking|security|users|master
     * @param string $action Action key e.g. created|updated|deleted|confirmed|cancelled|voided
     * @param array<int, array{type: string, id: int|string}> $locations Scoped locations affected
     * @param array<string, mixed> $meta Lightweight metadata
     */
    public function __construct(string $domain, string $action, array $locations = [], array $meta = [])
    {
        $this->domain = $domain;
        $this->action = $action;
        $this->locations = $locations;
        $this->meta = $meta;
    }

    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('global.realtime')];
        $seen = ['global.realtime' => true];

        foreach ($this->locations as $loc) {
            $type = $loc['type'] ?? null;
            $id = $loc['id'] ?? null;
            if (!$type || !$id) {
                continue;
            }
            $name = "location.{$type}.{$id}";
            if (!isset($seen[$name])) {
                $seen[$name] = true;
                $channels[] = new PrivateChannel($name);
            }
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'DomainDataChanged';
    }

    public function broadcastWith(): array
    {
        return [
            'domain' => $this->domain,
            'action' => $this->action,
            'locations' => $this->locations,
            'meta' => $this->meta,
            'timestamp' => now()->toIso8601String(),
        ];
    }
}
