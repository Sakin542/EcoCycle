<?php

namespace App\Enums;

/**
 * One stop on a route (STEP 13). It follows the pickup run's own status
 * (RouteStopSync): arrived / collecting → arrived, collected → done, missed → skipped.
 */
enum RouteStopStatus: string
{
    case Pending = 'pending';
    case Arrived = 'arrived';
    case Done = 'done';
    case Skipped = 'skipped';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Arrived => 'Arrived',
            self::Done => 'Done',
            self::Skipped => 'Skipped',
        };
    }

    /** Still to be worked (pending or at the door). */
    public function isOpen(): bool
    {
        return in_array($this, [self::Pending, self::Arrived], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
