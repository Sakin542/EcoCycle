<?php

namespace App\Enums;

/** How urgent a complaint is. Stored as a string column; validate with Rule::enum(). */
enum ComplaintPriority: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Urgent = 'urgent';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
