<?php

namespace App\Models;

use App\Enums\NotificationType;
use App\Services\NotificationBroadcaster;
use Database\Factories\NotificationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An in-app notification (table: user_notifications). Read it from a user as
 * $user->appNotifications: Laravel's Notifiable trait already owns
 * $user->notifications for its database channel.
 */
class Notification extends Model
{
    /** @use HasFactory<NotificationFactory> */
    use HasFactory;

    protected $table = 'user_notifications';

    /** user_id via $user->appNotifications(); read_at via markAsRead(). */
    protected $fillable = [
        'title',
        'message',
        'type',
        'data',
    ];

    /** Every new in-app notification is pushed to the recipient over the WebSocket. */
    protected static function booted(): void
    {
        static::created(fn (Notification $n) => app(NotificationBroadcaster::class)->created($n));
    }

    protected function casts(): array
    {
        return [
            'type' => NotificationType::class,
            'data' => 'array',
            'read_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function markAsRead(): void
    {
        if ($this->read_at === null) {
            $this->forceFill(['read_at' => now()])->save();
        }
    }

    public function isRead(): bool
    {
        return $this->read_at !== null;
    }

    /** The shape the API and the WebSocket both send. @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'message' => $this->message,
            'type' => $this->type?->value,
            'data' => $this->data,
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /** @param Builder<Notification> $query */
    public function scopeUnread(Builder $query): void
    {
        $query->whereNull('read_at');
    }
}
