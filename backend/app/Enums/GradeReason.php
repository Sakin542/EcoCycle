<?php

namespace App\Enums;

/** Why a material got grade C or was rejected (STEP 18). "other" needs text. */
enum GradeReason: string
{
    case Dirty = 'dirty';
    case Wet = 'wet';
    case Mixed = 'mixed';
    case Damaged = 'damaged';
    case WrongMaterial = 'wrong_material';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Dirty => 'Dirty',
            self::Wet => 'Wet',
            self::Mixed => 'Mixed materials',
            self::Damaged => 'Damaged',
            self::WrongMaterial => 'Wrong material',
            self::Other => 'Other',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
