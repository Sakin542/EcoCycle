<?php

namespace App\Enums;

/** Outcome of a staff review of a suggested duplicate pair (STEP 09). */
enum DuplicateReviewStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Separate = 'separate';
    case Related = 'related';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Awaiting review',
            self::Confirmed => 'Confirmed duplicate',
            self::Separate => 'Separate incidents',
            self::Related => 'Related reports',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
