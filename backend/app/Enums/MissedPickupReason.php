<?php

namespace App\Enums;

/** Why a resident says a pickup was missed (STEP 10). */
enum MissedPickupReason: string
{
    case NoShow = 'collector_no_show';
    case Delayed = 'delayed';
    case Partial = 'partial_collection';
    case WronglyCompleted = 'wrongly_completed';
    case CancelledUnnotified = 'cancelled_unnotified';

    public function label(): string
    {
        return match ($this) {
            self::NoShow => 'Collector did not arrive',
            self::Delayed => 'Delayed beyond the confirmed window',
            self::Partial => 'Only part of the waste was collected',
            self::WronglyCompleted => 'Wrongly marked as completed',
            self::CancelledUnnotified => 'Cancelled without notice',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
