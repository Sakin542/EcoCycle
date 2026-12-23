<?php

namespace App\Enums;

/**
 * A cleanup job for an approved waste report (STEP 09).
 *
 * pending_assignment → assigned → scheduled → in_progress → completed
 * plus: scheduled → scheduled (reschedule), completed → in_progress (completion
 * sent back), any active status → cancelled, and a reassignment ends the job as
 * reassigned and opens a new one for the new collector.
 */
enum CleanupAssignmentStatus: string
{
    case PendingAssignment = 'pending_assignment';
    case Assigned = 'assigned';
    case Scheduled = 'scheduled';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Reassigned = 'reassigned';

    public function label(): string
    {
        return match ($this) {
            self::PendingAssignment => 'Pending assignment',
            self::Assigned => 'Assigned',
            self::Scheduled => 'Scheduled',
            self::InProgress => 'In progress',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
            self::Reassigned => 'Reassigned',
        };
    }

    /** Still a live job: at most one per report (enforced by a unique index). */
    public function isActive(): bool
    {
        return ! in_array($this, [self::Cancelled, self::Reassigned], true);
    }

    /** Work has not been handed in yet. */
    public function isOpen(): bool
    {
        return in_array($this, [self::PendingAssignment, self::Assigned, self::Scheduled, self::InProgress], true);
    }

    /** @return list<self> */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::PendingAssignment => [self::Assigned, self::Cancelled],
            self::Assigned => [self::Scheduled, self::InProgress, self::Cancelled, self::Reassigned],
            self::Scheduled => [self::Scheduled, self::InProgress, self::Cancelled, self::Reassigned],
            self::InProgress => [self::Completed, self::Cancelled, self::Reassigned],
            self::Completed => [self::InProgress],
            self::Cancelled, self::Reassigned => [],
        };
    }

    public function canMoveTo(self $next): bool
    {
        return in_array($next, $this->nextStatuses(), true);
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
