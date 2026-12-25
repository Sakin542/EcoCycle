<?php

namespace App\Enums;

/**
 * STEP 19: how a payout is made. The app never sends money: cash is paid at a center, wallet and
 * bank transfers are sent by staff by hand outside the app and then recorded (Step 51 adds
 * online payments).
 */
enum RedemptionMethod: string
{
    case CashAtCenter = 'cash_at_center';
    case MobileWallet = 'mobile_wallet';
    case BankTransfer = 'bank_transfer';

    public function label(): string
    {
        return match ($this) {
            self::CashAtCenter => 'Cash at a recycling center',
            self::MobileWallet => 'Mobile wallet (sent by staff)',
            self::BankTransfer => 'Bank transfer (sent by staff)',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
