<?php

namespace App\Enums;

/** A resident pickup request, from booking to completion. Stored as a string column; validate with Rule::enum(). */
enum CollectionRequestStatus: string
{
    case Pending = 'pending';
    case Scheduled = 'scheduled';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
