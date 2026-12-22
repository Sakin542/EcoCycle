<?php

namespace App\Enums;

/** Checkpoints on a collection journey (waste_tracking). Stored as a string column; validate with Rule::enum(). */
enum TrackingStatus: string
{
    case Assigned = 'assigned';
    case EnRoute = 'en_route';
    case Arrived = 'arrived';
    case Collected = 'collected';
    case InTransit = 'in_transit';
    case Delivered = 'delivered';
    case Processed = 'processed';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
