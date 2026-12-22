<?php

namespace App\Enums;

/** One physical collection run for a request. Stored as a string column; validate with Rule::enum(). */
enum CollectionStatus: string
{
    case Scheduled = 'scheduled';
    case EnRoute = 'en_route';
    case Collected = 'collected';
    case Delivered = 'delivered';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
