<?php

namespace App\Models;

use App\Enums\DuplicateDetectionMethod;
use App\Enums\DuplicateReviewStatus;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pair of reports that may describe the same waste problem (STEP 09). Suggested by
 * DuplicateDetectionService and decided by staff; nothing is marked a duplicate, and no
 * report is removed, without a person confirming it. Every change is audited.
 */
class WasteReportDuplicate extends Model
{
    use RecordsAudit;

    /** Written only by DuplicateDetectionService. */
    protected $guarded = ['id', 'pair_low', 'pair_high'];

    protected function casts(): array
    {
        return [
            'similarity_score' => 'float',
            'distance_meters' => 'float',
            'signals' => 'array',
            'detection_method' => DuplicateDetectionMethod::class,
            'review_status' => DuplicateReviewStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function original(): BelongsTo
    {
        return $this->belongsTo(WasteReport::class, 'original_report_id')->withTrashed();
    }

    public function duplicate(): BelongsTo
    {
        return $this->belongsTo(WasteReport::class, 'duplicate_report_id')->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    /** The other report in the pair, seen from $reportId. */
    public function otherReportId(int $reportId): int
    {
        return $this->original_report_id === $reportId ? $this->duplicate_report_id : $this->original_report_id;
    }

    /** @param Builder<WasteReportDuplicate> $query */
    public function scopeInvolving(Builder $query, int $reportId): void
    {
        $query->where(fn ($q) => $q->where('original_report_id', $reportId)->orWhere('duplicate_report_id', $reportId));
    }

    /** @param Builder<WasteReportDuplicate> $query */
    public function scopePending(Builder $query): void
    {
        $query->where('review_status', DuplicateReviewStatus::Pending->value);
    }
}
