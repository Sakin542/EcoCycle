<?php

namespace App\Models;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\CleanupEvidenceType;
use App\Enums\WasteReportPriority;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A cleanup job for an approved waste report (STEP 09). The existing Collection model
 * belongs to pickup requests, so cleanup work has its own model. Status and people
 * change only through CleanupAssignmentService; every change is written to audit_logs.
 */
class CleanupAssignment extends Model
{
    use RecordsAudit;

    /** Written only by CleanupAssignmentService. */
    protected $guarded = ['id', 'active_slot'];

    protected $hidden = ['active_slot'];

    protected function casts(): array
    {
        return [
            'status' => CleanupAssignmentStatus::class,
            'priority' => WasteReportPriority::class,
            'assigned_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(WasteReport::class, 'waste_report_id')->withTrashed();
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collector_id')->withTrashed();
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by')->withTrashed();
    }

    public function reassignedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reassigned_from_id');
    }

    public function evidences(): HasMany
    {
        return $this->hasMany(CleanupEvidence::class)->orderBy('id');
    }

    public function beforeEvidences(): HasMany
    {
        return $this->evidences()->where('image_type', CleanupEvidenceType::Before->value);
    }

    public function afterEvidences(): HasMany
    {
        return $this->evidences()->where('image_type', CleanupEvidenceType::After->value);
    }

    public function completionReviews(): HasMany
    {
        return $this->hasMany(CleanupCompletionReview::class)->orderBy('id');
    }

    public function latestCompletionReview(): HasOne
    {
        return $this->hasOne(CleanupCompletionReview::class)->latestOfMany();
    }

    public function isAssignedTo(User $user): bool
    {
        return $this->collector_id !== null && $this->collector_id === $user->id;
    }

    /** @param Builder<CleanupAssignment> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', CleanupAssignmentStatus::activeValues());
    }
}
