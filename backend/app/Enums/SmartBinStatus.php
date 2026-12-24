<?php

namespace App\Enums;

/**
 * State of a smart bin (STEP 14). Stored as a string column; validate with Rule::enum().
 * full = the level is 100%; maintenance = a job is in progress; inactive = taken out of use
 * (cannot take readings). How full a bin is, is its condition (BinCondition), not its status.
 */
enum SmartBinStatus: string
{
    case Active = 'active';
    case Full = 'full';
    case Maintenance = 'maintenance';
    case Inactive = 'inactive';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Full => 'Full',
            self::Maintenance => 'In maintenance',
            self::Inactive => 'Inactive',
        };
    }

    /** In use: can be emptied and needs attention when full. */
    public function inService(): bool
    {
        return in_array($this, [self::Active, self::Full], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
