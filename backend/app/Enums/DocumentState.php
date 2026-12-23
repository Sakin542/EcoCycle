<?php

namespace App\Enums;

/** The state of a vehicle's current document of one type (computed, not stored). */
enum DocumentState: string
{
    case Valid = 'valid';
    case ExpiringSoon = 'expiring_soon';
    case Expired = 'expired';
    case Missing = 'missing';

    public function label(): string
    {
        return match ($this) {
            self::Valid => 'Valid',
            self::ExpiringSoon => 'Expiring soon',
            self::Expired => 'Expired',
            self::Missing => 'Missing',
        };
    }

    /** Worst first, for a vehicle's overall document state. */
    public function severity(): int
    {
        return match ($this) {
            self::Expired => 3,
            self::ExpiringSoon => 2,
            self::Missing => 1,
            self::Valid => 0,
        };
    }
}
