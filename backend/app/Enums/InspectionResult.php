<?php

namespace App\Enums;

/** What an inspection found (STEP 15). */
enum InspectionResult: string
{
    case Good = 'good';
    case NeedsCleaning = 'needs_cleaning';
    case NeedsRepair = 'needs_repair';

    public function label(): string
    {
        return match ($this) {
            self::Good => 'Good',
            self::NeedsCleaning => 'Needs cleaning',
            self::NeedsRepair => 'Needs repair',
        };
    }

    /** The items checked at every inspection: each is "ok" or "problem". */
    public const CHECKLIST = ['body', 'lid', 'lock', 'cleanliness', 'access', 'label'];

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
