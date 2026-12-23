<?php

namespace App\Enums;

/** Review of a missed pickup report. reported → under_review → confirmed → rescheduled | resolved, or rejected. */
enum MissedPickupStatus: string
{
    case Reported = 'reported';
    case UnderReview = 'under_review';
    case Confirmed = 'confirmed';
    case Rescheduled = 'rescheduled';
    case Resolved = 'resolved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Reported => 'Reported',
            self::UnderReview => 'Under review',
            self::Confirmed => 'Confirmed',
            self::Rescheduled => 'Rescheduled',
            self::Resolved => 'Resolved',
            self::Rejected => 'Rejected',
        };
    }

    /** Still being dealt with: at most one active report per request. */
    public function isActive(): bool
    {
        return in_array($this, [self::Reported, self::UnderReview, self::Confirmed], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
