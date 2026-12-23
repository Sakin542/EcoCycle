<?php

namespace App\Models;

use App\Enums\CompletionReviewStatus;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One round of "the collector says the cleanup is done; staff check it" (STEP 09).
 * A new row is written for every submission, so earlier rounds stay on record.
 */
class CleanupCompletionReview extends Model
{
    use RecordsAudit;

    /** Written only by CleanupAssignmentService. */
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => CompletionReviewStatus::class,
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(CleanupAssignment::class, 'cleanup_assignment_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by')->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }
}
