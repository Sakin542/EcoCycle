<?php

namespace App\Enums;

/** A resident report of illegal dumping or overflowing waste. Stored as a string column; validate with Rule::enum(). */
enum WasteReportStatus: string
{
    case Pending = 'pending';
    case UnderReview = 'under_review';
    case Resolved = 'resolved';
    case Rejected = 'rejected';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
