<?php

namespace App\Enums;

/**
 * One physical collection run for a request (STEP 10 lifecycle). Stored as a string column.
 *
 * assigned → en_route (on the way) → arrived → collecting → collected | partially_collected
 * plus missed, failed and cancelled; collected runs may later be delivered to a centre.
 * `scheduled` is kept for runs created before STEP 10.
 */
enum CollectionStatus: string
{
    case Scheduled = 'scheduled';
    case Assigned = 'assigned';
    case EnRoute = 'en_route';
    case Arrived = 'arrived';
    case Collecting = 'collecting';
    case Collected = 'collected';
    case PartiallyCollected = 'partially_collected';
    case Delivered = 'delivered';
    case Missed = 'missed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Scheduled => 'Scheduled',
            self::Assigned => 'Collector assigned',
            self::EnRoute => 'On the way',
            self::Arrived => 'Arrived',
            self::Collecting => 'Collecting',
            self::Collected => 'Completed',
            self::PartiallyCollected => 'Partially completed',
            self::Delivered => 'Delivered',
            self::Missed => 'Missed',
            self::Failed => 'Failed',
            self::Cancelled => 'Cancelled',
        };
    }

    /** The run is still live (a collector is expected at the address). */
    public function isActive(): bool
    {
        return in_array($this, [self::Scheduled, self::Assigned, self::EnRoute, self::Arrived, self::Collecting], true);
    }

    /** Moves a collector may make on their own run. @return list<self> */
    public function collectorNextStatuses(): array
    {
        return match ($this) {
            self::Scheduled, self::Assigned => [self::EnRoute, self::Missed],
            self::EnRoute => [self::Arrived, self::Missed],
            self::Arrived => [self::Collecting, self::Missed],
            self::Collecting => [self::Collected, self::PartiallyCollected],
            // STEP 11: the collector drops the waste at a centre.
            self::Collected, self::PartiallyCollected => [self::Delivered],
            default => [],
        };
    }

    public function collectorCanMoveTo(self $next): bool
    {
        return in_array($next, $this->collectorNextStatuses(), true);
    }

    /** @return list<string> */
    public static function activeValues(): array
    {
        return array_values(array_map(fn (self $s) => $s->value, array_filter(self::cases(), fn (self $s) => $s->isActive())));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
