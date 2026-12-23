<?php

namespace App\Models;

use App\Enums\MissedPickupReason;
use App\Enums\MissedPickupStatus;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A resident's report that a pickup did not happen as promised (STEP 10). Every change is
 * audited, and each review step is also written to the request's status history.
 */
class MissedPickupReport extends Model
{
    use RecordsAudit;

    /** Written only by MissedPickupService. */
    protected $guarded = ['id', 'active_slot'];

    protected $hidden = ['active_slot'];

    protected function casts(): array
    {
        return [
            'reason' => MissedPickupReason::class,
            'status' => MissedPickupStatus::class,
            'reviewed_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function collectionRequest(): BelongsTo
    {
        return $this->belongsTo(CollectionRequest::class)->withTrashed();
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    /** @param Builder<MissedPickupReport> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', [MissedPickupStatus::Reported->value, MissedPickupStatus::UnderReview->value, MissedPickupStatus::Confirmed->value]);
    }
}
