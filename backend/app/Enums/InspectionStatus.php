<?php

namespace App\Enums;

/** A bin inspection (STEP 15). "Overdue" is not a status: it is a due inspection past its date. */
enum InspectionStatus: string
{
    case Due = 'due';
    case Completed = 'completed';
    case Skipped = 'skipped';

    public function label(): string
    {
        return match ($this) {
            self::Due => 'Due',
            self::Completed => 'Completed',
            self::Skipped => 'Skipped',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
