<?php

namespace App\Enums;

/** The result of checking a resident's bin report (STEP 15). Not reviewed yet = NULL. */
enum BinReportReview: string
{
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Confirmed => 'Confirmed',
            self::Rejected => 'Not confirmed',
        };
    }
}
