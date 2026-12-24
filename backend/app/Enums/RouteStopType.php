<?php

namespace App\Enums;

/** What a route stop is: a resident's pickup, or emptying a smart bin (a bin task, STEP 16). */
enum RouteStopType: string
{
    case Pickup = 'pickup';
    case Bin = 'bin';

    public function label(): string
    {
        return $this === self::Bin ? 'Bin' : 'Pickup';
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
