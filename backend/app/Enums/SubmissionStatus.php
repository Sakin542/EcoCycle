<?php

namespace App\Enums;

/**
 * A recycling submission (STEP 18): draft → submitted → accepted → received → completed.
 * Other ends: rejected (by the center), cancelled (by the resident or with the pickup), expired
 * (a drop-off that never arrived). Set by RecyclingSubmissionService, never mass assigned.
 */
enum SubmissionStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Accepted = 'accepted';
    case Received = 'received';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Submitted => 'Submitted',
            self::Accepted => 'Accepted by the center',
            self::Received => 'Received at the center',
            self::Completed => 'Completed',
            self::Rejected => 'Rejected',
            self::Cancelled => 'Cancelled',
            self::Expired => 'Expired',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Draft => '✎',
            self::Submitted => '↗',
            self::Accepted => '✓',
            self::Received => '↓',
            self::Completed => '★',
            self::Rejected => '✕',
            self::Cancelled => '⊘',
            self::Expired => '⌛',
        };
    }

    /** The resident may still change materials, center and day. */
    public function editable(): bool
    {
        return in_array($this, [self::Draft, self::Submitted], true);
    }

    /** The resident may still cancel (until the center has received it). */
    public function cancellable(): bool
    {
        return in_array($this, [self::Draft, self::Submitted, self::Accepted], true);
    }

    /** Counts towards the "open submissions" limit. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Draft, self::Submitted, self::Accepted, self::Received], true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Completed, self::Rejected, self::Cancelled, self::Expired], true);
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return array_values(array_map(fn (self $s) => $s->value, array_filter(self::cases(), fn (self $s) => $s->isOpen())));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
