<?php

namespace App\Enums;

/** Where a fill-level reading came from (STEP 14): typed in by a person, or "mark as emptied". */
enum BinReadingSource: string
{
    case Manual = 'manual';
    case Emptied = 'emptied';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
