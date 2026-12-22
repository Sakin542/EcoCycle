<?php

namespace App\Enums;

/** A request to spend reward points. Stored as a string column; validate with Rule::enum(). */
enum RedemptionStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Fulfilled = 'fulfilled';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
