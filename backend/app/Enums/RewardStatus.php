<?php

namespace App\Enums;

/** Whether a reward ledger row counts towards the balance. Stored as a string column; validate with Rule::enum(). */
enum RewardStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Cancelled = 'cancelled';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
