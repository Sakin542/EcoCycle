<?php

namespace App\Enums;

/**
 * Whether a bin's level is recent (STEP 15), worked out from last_reading_at (never stored).
 * Only bins in use (active or full) are tracked; resident reports and estimates do not count.
 */
enum BinFreshness: string
{
    case UpToDate = 'up_to_date';
    case NoRecentUpdate = 'no_recent_update';
    case NeverUpdated = 'never_updated';

    public function label(): string
    {
        return match ($this) {
            self::UpToDate => 'Up to date',
            self::NoRecentUpdate => 'No recent update',
            self::NeverUpdated => 'Never updated',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
