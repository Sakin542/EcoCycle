<?php

namespace App\Services;

use App\Events\NotificationCreated;
use App\Events\NotificationsRead;
use App\Models\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Pushes notification changes over the WebSocket server.
 *
 * - Waits for the surrounding database transaction to commit, so a rolled-back
 *   change is never announced and the client can fetch what it was told about.
 * - Never fails the request: if the WebSocket server is down, the error is logged
 *   (rescue) and the notification is still saved. The app catches up when it reconnects.
 */
class NotificationBroadcaster
{
    public function created(Notification $notification): void
    {
        DB::afterCommit(fn () => rescue(function () use ($notification) {
            $unread = Notification::query()->where('user_id', $notification->user_id)->unread()->count();
            broadcast(new NotificationCreated($notification, $unread));
        }));
    }

    /** @param  list<int>|null  $ids  null = all */
    public function read(int $userId, ?array $ids): void
    {
        DB::afterCommit(fn () => rescue(function () use ($userId, $ids) {
            $unread = Notification::query()->where('user_id', $userId)->unread()->count();
            broadcast(new NotificationsRead($userId, $ids, $unread));
        }));
    }
}
