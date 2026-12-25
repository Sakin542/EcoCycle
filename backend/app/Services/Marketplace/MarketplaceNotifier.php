<?php

namespace App\Services\Marketplace;

use App\Enums\NotificationType;
use App\Enums\PermissionSlug;
use App\Enums\UserStatus;
use App\Models\ModerationAction;
use App\Models\Notification;
use App\Models\User;

/**
 * STEP 20: in-app messages for the marketplace, the reuse board and moderation. Each is sent once
 * (a dedupe key). Chat messages from one conversation are combined into one unread notice. A
 * notice never says who reported something.
 */
class MarketplaceNotifier
{
    private static bool $quiet = false;

    /** Runs `$fn` without sending anything (the development seeder runs on every start). */
    public static function quietly(callable $fn): mixed
    {
        $was = self::$quiet;
        self::$quiet = true;
        try {
            return $fn();
        } finally {
            self::$quiet = $was;
        }
    }

    public function send(?User $user, string $key, string $title, string $message, string $path, string $event): void
    {
        if (self::$quiet || ! $user || ! $user->isActive() || Notification::query()->where('user_id', $user->id)->where('data->dedupe_key', $key)->exists()) {
            return;
        }
        $user->appNotifications()->create(['title' => mb_substr($title, 0, 255), 'message' => mb_substr($message, 0, 1000), 'type' => NotificationType::System,
            'data' => ['event' => $event, 'dedupe_key' => $key, 'path' => $path]]);
    }

    /** One unread notice per conversation: an existing unread one is updated instead of adding another. */
    public function combined(?User $user, string $key, string $title, string $message, string $path, string $event): void
    {
        if (self::$quiet || ! $user || ! $user->isActive()) {
            return;
        }
        $open = Notification::query()->where('user_id', $user->id)->where('data->group_key', $key)->whereNull('read_at')->first();
        if ($open) {
            $count = (int) (($open->data['count'] ?? 1) + 1);
            $open->forceFill(['title' => mb_substr($title, 0, 255), 'message' => "{$count} new messages. ".mb_substr($message, 0, 900),
                'data' => array_merge($open->data ?? [], ['count' => $count])])->save();

            return;
        }
        $user->appNotifications()->create(['title' => mb_substr($title, 0, 255), 'message' => mb_substr($message, 0, 1000), 'type' => NotificationType::System,
            'data' => ['event' => $event, 'group_key' => $key, 'count' => 1, 'path' => $path]]);
    }

    public function admins(PermissionSlug $permission, string $title, string $message, string $path, string $key): void
    {
        User::query()->where('status', UserStatus::Active->value)->whereHas('roles.permissions', fn ($q) => $q->where('slug', $permission->value))
            ->get()->each(fn (User $u) => $this->send($u, $key, $title, $message, $path, 'marketplace_admin'));
    }

    public function moderated(ModerationAction $a, string $title, string $path): void
    {
        $text = match ($a->action->value) {
            'keep' => 'Our team checked it and found no problem. It is visible again.',
            'hide' => 'It is hidden. Reason: '.$a->reason,
            'remove' => 'It was removed. Reason: '.$a->reason,
            'warn' => 'This is a warning. Reason: '.$a->reason,
            'suspend' => 'You cannot post, offer or chat on the marketplace and reuse board until '.$a->until?->setTimezone(config('ecocycle.marketplace.timezone'))->format('j M Y')
                .'. Open orders can still be finished. Reason: '.$a->reason,
            default => $a->reason,
        };
        $this->send(User::query()->find($a->target_user_id), "moderation-action:{$a->id}", $a->action->value === 'keep' ? "Checked: {$title}" : "Moderation: {$title}",
            $text.($a->action->value === 'keep' ? '' : ' You can appeal once from your marketplace page.'), $path, 'moderation');
    }
}
