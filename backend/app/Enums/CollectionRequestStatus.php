<?php

namespace App\Enums;

/**
 * A resident's pickup request, from booking to completion (STEP 10). Stored as a string column.
 *
 * pending (awaiting approval) → approved → scheduled → assigned → in_progress → completed
 * plus rejected, cancelled, missed and partially_completed. A rescheduled request keeps
 * its status; the change is recorded in collection_status_histories as a "rescheduled" event.
 */
enum CollectionRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Scheduled = 'scheduled';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case PartiallyCompleted = 'partially_completed';
    case Missed = 'missed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending approval',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
            self::Scheduled => 'Scheduled',
            self::Assigned => 'Collector assigned',
            self::InProgress => 'Collection in progress',
            self::Completed => 'Completed',
            self::PartiallyCompleted => 'Partially completed',
            self::Missed => 'Missed',
            self::Cancelled => 'Cancelled',
        };
    }

    /** Still holds a time-slot booking. */
    public function holdsSlot(): bool
    {
        return in_array($this, [self::Pending, self::Approved, self::Scheduled, self::Assigned, self::InProgress], true);
    }

    /** The resident may still change or cancel it (before a collector is on the way). */
    public function residentCanChange(): bool
    {
        return in_array($this, [self::Pending, self::Approved, self::Scheduled], true);
    }

    public function residentCanCancel(): bool
    {
        return in_array($this, [self::Pending, self::Approved, self::Scheduled, self::Assigned], true);
    }

    /** Statuses staff may set directly through the status endpoint, from this one. @return list<self> */
    public function staffNextStatuses(): array
    {
        return match ($this) {
            self::Pending => [self::Cancelled],
            self::Approved, self::Scheduled, self::Assigned => [self::Cancelled, self::Missed],
            self::InProgress => [self::Completed, self::PartiallyCompleted, self::Missed, self::Cancelled],
            self::Missed => [self::Cancelled],
            self::PartiallyCompleted => [self::Completed],
            self::Completed, self::Rejected, self::Cancelled => [],
        };
    }

    /** @return list<string> */
    public static function slotHoldingValues(): array
    {
        return array_values(array_map(fn (self $s) => $s->value, array_filter(self::cases(), fn (self $s) => $s->holdsSlot())));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
