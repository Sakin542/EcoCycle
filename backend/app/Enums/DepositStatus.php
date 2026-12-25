<?php

namespace App\Enums;

/** STEP 19: a waste bank deposit. Stored as a string column; validate with Rule::enum(). */
enum DepositStatus: string
{
    case PendingPrice = 'pending_price';
    case PendingReview = 'pending_review';
    case Credited = 'credited';
    case Rejected = 'rejected';
    case Reversed = 'reversed';

    public function label(): string
    {
        return match ($this) {
            self::PendingPrice => 'Waiting for a price',
            self::PendingReview => 'Waiting for review',
            self::Credited => 'Credited',
            self::Rejected => 'Rejected',
            self::Reversed => 'Reversed',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::PendingPrice, self::PendingReview => '⏳',
            self::Credited => '✓',
            self::Rejected => '✕',
            self::Reversed => '↺',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
