<?php

namespace App\Enums;

/**
 * Whether staff have confirmed that a waste report describes a real problem (STEP 09).
 * Kept apart from the operational WasteReportStatus: verification decides IF the
 * report goes forward; the operational status tracks the cleanup work itself.
 */
enum ReportVerificationStatus: string
{
    case Pending = 'pending';
    case UnderReview = 'under_review';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Duplicate = 'duplicate';
    case NeedsMoreEvidence = 'needs_more_evidence';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending verification',
            self::UnderReview => 'Under review',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
            self::Duplicate => 'Duplicate',
            self::NeedsMoreEvidence => 'Needs more evidence',
        };
    }

    /** No decision yet: the report can still be approved, rejected or marked a duplicate. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Pending, self::UnderReview, self::NeedsMoreEvidence], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
