<?php

namespace App\Enums;

/** Movements of waste quantity attributed to a user. Stored as a string column; validate with Rule::enum(). */
enum WasteTransactionType: string
{
    case Collection = 'collection';
    case DropOff = 'drop_off';
    case Sale = 'sale';
    case Adjustment = 'adjustment';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
