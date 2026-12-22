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

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
