<?php

namespace App\Enums;

/**
 * A problem reported on a bin: by staff or a collector (STEP 14), or by a resident (STEP 15,
 * see residentTypes()). "full" is a resident's "bin is full" report; it never sets a level.
 */
enum BinProblemType: string
{
    case Damaged = 'damaged';
    case Blocked = 'blocked';
    case LidBroken = 'lid_broken';
    case Overflowing = 'overflowing';
    case Other = 'other';
    case Full = 'full';

    public function label(): string
    {
        return match ($this) {
            self::Damaged => 'Damaged',
            self::Blocked => 'Blocked',
            self::LidBroken => 'Lid broken',
            self::Overflowing => 'Overflowing',
            self::Other => 'Other',
            self::Full => 'Full',
        };
    }

    /** What a resident may report (STEP 15). @return list<string> */
    public static function residentTypes(): array
    {
        return [self::Full->value, self::Overflowing->value, self::Damaged->value, self::Blocked->value, self::LidBroken->value];
    }

    /** A photo is required when a resident reports these. */
    public function needsResidentPhoto(): bool
    {
        return in_array($this, [self::Full, self::Overflowing], true);
    }

    /** Confirming these asks for the real level and saves a reading. */
    public function isFillProblem(): bool
    {
        return in_array($this, [self::Full, self::Overflowing], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
