<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A pickup, waste report, cleanup job or collector changed. Sent to staff on `live.{topic}`
 * and to the people it belongs to (owner, assigned collector) on users.{id}. The payload is
 * only the topic and id: pages fetch the record again through the API, so every permission
 * and privacy rule still applies.
 */
class RecordChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    /** @param list<int> $userIds */
    public function __construct(public string $topic, public int $id, public array $userIds = []) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_merge([new PrivateChannel('live.'.$this->topic)], array_map(fn ($u) => new PrivateChannel('users.'.$u), $this->userIds));
    }

    public function broadcastAs(): string
    {
        return 'record.changed';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['topic' => $this->topic, 'id' => $this->id];
    }
}
