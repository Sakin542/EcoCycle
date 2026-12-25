<?php

namespace App\Enums;

/** STEP 19: a material price. Only `active` prices pay deposits. Stored as a string column. */
enum MaterialPriceStatus: string
{
    case Active = 'active';
    case Suggested = 'suggested';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Suggested => 'Waiting for approval',
            self::Rejected => 'Rejected',
            self::Cancelled => 'Cancelled',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Active => '✓',
            self::Suggested => '…',
            self::Rejected => '✕',
            self::Cancelled => '⊘',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
