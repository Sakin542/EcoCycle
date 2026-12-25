<?php

namespace App\Models;

use App\Enums\SubmissionMethod;
use App\Enums\SubmissionStatus;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A resident's recyclables for one center (STEP 18): a drop-off (they show the code at the
 * center) or a pickup (one normal collection request). Status, code, center decisions and
 * dates are set by RecyclingSubmissionService, never mass assigned.
 */
class RecyclingSubmission extends Model
{
    use RecordsAudit;

    protected $fillable = ['notes'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'status' => SubmissionStatus::class,
            'method' => SubmissionMethod::class,
            'planned_date' => 'date',
            'submitted_at' => 'datetime',
            'accepted_at' => 'datetime',
            'received_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'expired_at' => 'datetime',
            'reminded_for' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(RecyclingCenter::class, 'recycling_center_id')->withTrashed();
    }

    public function collectionRequest(): BelongsTo
    {
        return $this->belongsTo(CollectionRequest::class)->withTrashed();
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class)->withTrashed();
    }

    public function timeSlot(): BelongsTo
    {
        return $this->belongsTo(PickupTimeSlot::class, 'pickup_time_slot_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RecyclingSubmissionItem::class)->orderBy('position')->orderBy('id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(RecyclingSubmissionHistory::class)->orderBy('created_at')->orderBy('id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by')->withTrashed();
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', SubmissionStatus::openValues());
    }

    public function isPickup(): bool
    {
        return $this->method === SubmissionMethod::Pickup;
    }

    /** STEP 19: the waste bank deposit this submission earned. */
    public function deposit(): HasOne
    {
        return $this->hasOne(WasteBankDeposit::class);
    }
}
