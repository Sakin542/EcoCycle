<?php

namespace App\Enums;

/** What a route stop is. Only pickups for now; smart bin stops ("bin") arrive in STEP 16. */
enum RouteStopType: string
{
    case Pickup = 'pickup';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
