<?php

namespace App\Enums;

/** Preferred pickup window. Stored as a string column; validate with Rule::enum(). */
enum TimeSlot: string
{
    case Morning = 'morning';
    case Afternoon = 'afternoon';
    case Evening = 'evening';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
