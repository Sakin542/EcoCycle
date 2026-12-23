<?php

namespace App\Models;

use App\Enums\CollectionStatus;
use App\Enums\VerificationStatus;
use App\Models\Concerns\RecordsAudit;
use App\Services\Routing\RouteStopSync;
use Database\Factories\CollectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One physical collection run that fulfils a CollectionRequest.
 * (Named after the domain; unrelated to Laravel's Collection class.)
 * STEP 10: created when a collector is assigned; progress timestamps and the
 * assignment history (collection_assignments) are written by CollectionAssignmentService.
 */
class Collection extends Model
{
    /** @use HasFactory<CollectionFactory> */
    use HasFactory, RecordsAudit;

    /** collection_status and the proof-verification fields change only through CollectionAssignmentService. */
    protected $fillable = [
        'collection_request_id',
        'collector_id',
        'vehicle_id',
        'actual_collection_date',
        'actual_weight',
        'notes',
        'proof_image_path',
        'scheduled_date',
        'pickup_time_slot_id',
        'actual_quantity',
        'failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'actual_collection_date' => 'datetime',
            'actual_weight' => 'decimal:2',
            'collection_status' => CollectionStatus::class,
            'scheduled_date' => 'date',
            'actual_quantity' => 'decimal:2',
            'assigned_at' => 'datetime',
            'en_route_at' => 'datetime',
            'arrived_at' => 'datetime',
            'collecting_at' => 'datetime',
            'completed_at' => 'datetime',
            'delivered_at' => 'datetime',
            'failed_at' => 'datetime',
            'proof_latitude' => 'decimal:7',
            'proof_longitude' => 'decimal:7',
            'verification_status' => VerificationStatus::class,
            'proof_checks' => 'array',
            'verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // STEP 13: route stops follow their run (arrived, done, skipped, removed when it leaves the route).
        static::updated(function (Collection $run) {
            if ($run->wasChanged(['collection_status', 'collector_id', 'scheduled_date', 'pickup_time_slot_id'])) {
                app(RouteStopSync::class)->runChanged($run);
            }
        });
    }

    public function collectionRequest(): BelongsTo
    {
        return $this->belongsTo(CollectionRequest::class)->withTrashed();
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class)->withTrashed();
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function timeSlot(): BelongsTo
    {
        return $this->belongsTo(PickupTimeSlot::class, 'pickup_time_slot_id');
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by')->withTrashed();
    }

    /** The staff member who checked the proof photo. */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by')->withTrashed();
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(CollectionAssignment::class)->orderBy('id');
    }

    /** Journey checkpoints, oldest first. */
    public function trackingEvents(): HasMany
    {
        return $this->hasMany(WasteTracking::class)->orderBy('recorded_at');
    }

    public function recyclingTransactions(): HasMany
    {
        return $this->hasMany(RecyclingTransaction::class);
    }

    public function rewards(): HasMany
    {
        return $this->hasMany(Reward::class);
    }

    public function wasteTransactions(): HasMany
    {
        return $this->hasMany(WasteTransaction::class);
    }

    /** @param Builder<Collection> $query */
    public function scopeStatus(Builder $query, CollectionStatus $status): void
    {
        $query->where('collection_status', $status->value);
    }
}
