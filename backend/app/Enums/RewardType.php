<?php

namespace App\Enums;

/** Why reward points were credited or debited. Stored as a string column; validate with Rule::enum(). */
enum RewardType: string
{
    case Collection = 'collection';
    case Recycling = 'recycling';
    case WasteReport = 'waste_report';
    case CleanupEvent = 'cleanup_event';
    case Referral = 'referral';
    case Redemption = 'redemption';
    case Adjustment = 'adjustment';
    case Reversal = 'reversal';

    public function label(): string
    {
        return match ($this) {
            self::Collection => 'Pickup collected',
            self::Recycling => 'Recycling',
            self::WasteReport => 'Waste report',
            self::CleanupEvent => 'Cleanup event',
            self::Referral => 'Referral',
            self::Redemption => 'Redeemed',
            self::Adjustment => 'Adjustment',
            self::Reversal => 'Taken back (correction)',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
