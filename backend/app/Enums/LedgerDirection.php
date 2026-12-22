<?php

namespace App\Enums;

/** Whether a ledger row adds to or takes from a balance. Stored as a string column; validate with Rule::enum(). */
enum LedgerDirection: string
{
    case Credit = 'credit';
    case Debit = 'debit';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
