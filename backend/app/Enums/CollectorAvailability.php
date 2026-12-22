<?php

namespace App\Enums;

/** Whether a collector can take work right now. Stored as a string column; validate with Rule::enum(). */
enum CollectorAvailability: string
{
    case Available = 'available';
    case OnDuty = 'on_duty';
    case OffDuty = 'off_duty';
    case OnLeave = 'on_leave';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
