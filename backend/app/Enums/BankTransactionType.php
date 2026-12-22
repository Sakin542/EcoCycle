<?php

namespace App\Enums;

/** Entries in a waste bank ledger. Stored as a string column; validate with Rule::enum(). */
enum BankTransactionType: string
{
    case Deposit = 'deposit';
    case Withdrawal = 'withdrawal';
    case Adjustment = 'adjustment';
    case Reversal = 'reversal';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
