<?php

namespace App\Enums;

/** One collector/vehicle assignment of a collection run (history in collection_assignments). */
enum CollectionAssignmentStatus: string
{
    case Active = 'active';
    case Reassigned = 'reassigned';
    case Released = 'released';
    case Completed = 'completed';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
