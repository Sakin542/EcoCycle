<?php

namespace App\Enums;

/** Staff check of a cleanup a collector reported as done (STEP 09). */
enum CompletionReviewStatus: string
{
    case AwaitingReview = 'awaiting_review';
    case CompletionApproved = 'completion_approved';
    case CompletionRejected = 'completion_rejected';
    case AdditionalEvidenceRequired = 'evidence_required';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingReview => 'Awaiting review',
            self::CompletionApproved => 'Completion approved',
            self::CompletionRejected => 'Completion rejected',
            self::AdditionalEvidenceRequired => 'Additional evidence required',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
