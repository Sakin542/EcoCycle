<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something about a collection route changed (STEP 13, live): a new collector position, a
 * stop's status, the order, start / finish / cancel. Staff hear every route on the private
 * `collection-routes` channel (routes.manage); the route's collector hears it on users.{id}.
 * The payload includes the live position, so it is never sent to residents.
 */
class RouteChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    /** @param list<string> $parts @param array<string, mixed> $snapshot */
    public function __construct(public int $routeId, public array $parts, public array $snapshot, public ?int $collectorUserId = null) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_merge([new PrivateChannel('collection-routes')], $this->collectorUserId ? [new PrivateChannel('users.'.$this->collectorUserId)] : []);
    }

    public function broadcastAs(): string
    {
        return 'route.changed';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['route_id' => $this->routeId, 'parts' => $this->parts] + $this->snapshot;
    }
}
