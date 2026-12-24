<?php

namespace App\Enums;

/**
 * What the existing vision models say about a recycling photo (STEP 18, Part B). A hint only:
 * it never blocks, rejects, changes a material or chooses a grade.
 */
enum PhotoCheckResult: string
{
    case Ok = 'ok';
    case DifferentMaterial = 'different_material';
    case Mixed = 'mixed';
    case Unclear = 'unclear';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
