<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The resident's tracking card should refresh (STEP 13, live). Sent on the resident's own
 * users.{id} channel with only the pickup id: never a position, the route or other addresses.
 * The card then asks GET /collection-requests/{id}/tracking, which applies the privacy rules.
 */
class PickupTrackingChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public int $residentUserId, public int $collectionRequestId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('users.'.$this->residentUserId);
    }

    public function broadcastAs(): string
    {
        return 'pickup.tracking';
    }

    /** @return array<string, int> */
    public function broadcastWith(): array
    {
        return ['collection_request_id' => $this->collectionRequestId];
    }
}
