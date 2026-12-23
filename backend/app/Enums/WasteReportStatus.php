<?php

namespace App\Enums;

/**
 * Where a waste report is in the review workflow (STEP 08). Stored as a string column.
 *
 * submitted → under_review → verified → assigned → in_progress → resolved → closed
 * plus under_review/verified → rejected, assigned → under_review, in_progress → assigned.
 */
enum WasteReportStatus: string
{
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Submitted',
            self::UnderReview => 'Under review',
            self::Verified => 'Verified',
            self::Rejected => 'Rejected',
            self::Assigned => 'Assigned',
            self::InProgress => 'In progress',
            self::Resolved => 'Resolved',
            self::Closed => 'Closed',
        };
    }

    /** @return list<self> Statuses staff may move a report to from this one. */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::Submitted => [self::UnderReview],
            self::UnderReview => [self::Verified, self::Rejected],
            self::Verified => [self::Assigned, self::Rejected],
            self::Assigned => [self::InProgress, self::UnderReview],
            self::InProgress => [self::Resolved, self::Assigned],
            self::Resolved => [self::Closed],
            self::Rejected, self::Closed => [],
        };
    }

    public function canMoveTo(self $next): bool
    {
        return in_array($next, $this->nextStatuses(), true);
    }

    /** Moves that undo a decision need a written reason. */
    public function needsReasonFor(self $next): bool
    {
        return $next === self::Rejected
            || ($this === self::Assigned && $next === self::UnderReview)
            || ($this === self::InProgress && $next === self::Assigned);
    }

    /** Still open for staff work (not rejected, resolved or closed). */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Rejected, self::Resolved, self::Closed], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
