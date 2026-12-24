<?php

namespace App\Enums;

/** What kind of bin it is (STEP 14). Stored as a string column. */
enum BinType: string
{
    case Street = 'street';
    case Household = 'household';
    case Community = 'community';
    case Commercial = 'commercial';
    case Underground = 'underground';
    case RecyclingStation = 'recycling_station';

    public function label(): string
    {
        return match ($this) {
            self::Street => 'Street bin',
            self::Household => 'Household bin',
            self::Community => 'Community bin',
            self::Commercial => 'Commercial bin',
            self::Underground => 'Underground bin',
            self::RecyclingStation => 'Recycling station',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
