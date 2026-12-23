<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Notifications were marked read, so the user's other open tabs and devices can
 * update their unread count. `ids` is null when all were marked read.
 */
class NotificationsRead implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param  list<int>|null  $ids */
    public function __construct(public int $userId, public ?array $ids, public int $unreadCount) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('users.'.$this->userId);
    }

    public function broadcastAs(): string
    {
        return 'notifications.read';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['ids' => $this->ids, 'unread_count' => $this->unreadCount];
    }
}
