<?php

namespace App\Enums;

/** Why an overflow event opened (STEP 14): the level reached the limit, or a person reported it. */
enum OverflowCause: string
{
    case Level = 'level';
    case Reported = 'reported';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
