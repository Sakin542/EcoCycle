<?php

namespace App\Enums;

/** A user registration for a cleanup event. Stored as a string column; validate with Rule::enum(). */
enum ParticipantStatus: string
{
    case Registered = 'registered';
    case Attended = 'attended';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
