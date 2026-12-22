<?php

namespace App\Enums;

/** Progress of waste at a recycling centre. Stored as a string column; validate with Rule::enum(). */
enum ProcessingStatus: string
{
    case Received = 'received';
    case Sorting = 'sorting';
    case Processing = 'processing';
    case Completed = 'completed';
    case Rejected = 'rejected';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
