<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something about a vehicle changed (details, status, assignment, documents, maintenance,
 * fuel or trip logs). Staff pages listen on `vehicles`; a collector hears about their own
 * vehicle on `users.{id}`. The payload only says what changed; pages reload what they show,
 * so no costs leak to collectors.
 */
class VehicleChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    /** @param list<string> $parts @param list<int> $collectorUserIds */
    public function __construct(public int $vehicleId, public array $parts, public array $collectorUserIds = []) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_merge([new PrivateChannel('vehicles')], array_map(fn ($id) => new PrivateChannel('users.'.$id), $this->collectorUserIds));
    }

    public function broadcastAs(): string
    {
        return 'vehicle.changed';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['vehicle_id' => $this->vehicleId, 'parts' => $this->parts];
    }
}
