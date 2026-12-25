<?php

namespace App\Enums;

/** STEP 19: a waste bank payout request. Stored as a string column; validate with Rule::enum(). */
enum WasteBankRedemptionStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Paid = 'paid';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for approval',
            self::Approved => 'Approved, not paid yet',
            self::Paid => 'Paid',
            self::Rejected => 'Rejected',
            self::Cancelled => 'Cancelled',
            self::Expired => 'Expired',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Pending => '⏳',
            self::Approved => '✓',
            self::Paid => '৳',
            self::Rejected => '✕',
            self::Cancelled => '⊘',
            self::Expired => '⌛',
        };
    }

    /** Requests that still hold money. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Pending, self::Approved], true);
    }

    /** @return list<string> */
    public static function open(): array
    {
        return [self::Pending->value, self::Approved->value];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
