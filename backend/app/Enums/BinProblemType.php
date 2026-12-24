<?php

namespace App\Enums;

/** A problem a collector or staff member reports on a bin (STEP 14). */
enum BinProblemType: string
{
    case Damaged = 'damaged';
    case Blocked = 'blocked';
    case LidBroken = 'lid_broken';
    case Overflowing = 'overflowing';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Damaged => 'Damaged',
            self::Blocked => 'Blocked',
            self::LidBroken => 'Lid broken',
            self::Overflowing => 'Overflowing',
            self::Other => 'Other',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
