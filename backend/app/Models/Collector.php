<?php

namespace App\Models;

use App\Enums\CollectionStatus;
use App\Enums\CollectorAvailability;
use App\Enums\PermissionSlug;
use App\Enums\VerificationStatus;
use App\Models\Concerns\RecordsAudit;
use Database\Factories\CollectorFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Operational profile of a Collection Agent user (one per user).
 * STEP 11: registered and verified by staff through CollectorService; every change is audited.
 */
class Collector extends Model
{
    /** @use HasFactory<CollectorFactory> */
    use HasFactory, RecordsAudit, SoftDeletes;

    /** user_id, verification_status and the verifier fields are set by CollectorService only. */
    protected $fillable = [
        'employee_code',
        'availability_status',
        'joining_date',
        'service_area',
        'emergency_contact_name',
        'emergency_contact_phone',
        'staff_notes',
    ];

    protected function casts(): array
    {
        return [
            'availability_status' => CollectorAvailability::class,
            'verification_status' => VerificationStatus::class,
            'joining_date' => 'date',
            'verified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by')->withTrashed();
    }

    /** Runs that still need the collector (assigned … collecting). */
    public function openCollections(): HasMany
    {
        return $this->collections()->whereIn('collection_status', CollectionStatus::activeValues());
    }

    /**
     * May be given pickups: verified, an active account holding the collector permission,
     * and available or on duty (not off duty or on leave). @see CollectionAssignmentService
     */
    public function isEligible(): bool
    {
        return $this->verification_status === VerificationStatus::Verified
            && $this->user?->isActive()
            && $this->user->hasPermission(PermissionSlug::PickupsViewAssigned)
            && in_array($this->availability_status, [CollectorAvailability::Available, CollectorAvailability::OnDuty], true);
    }

    public function collections(): HasMany
    {
        return $this->hasMany(Collection::class);
    }

    public function vehicleAssignments(): HasMany
    {
        return $this->hasMany(CollectorVehicleAssignment::class);
    }

    /** Every vehicle this collector has driven, with assignment dates. */
    public function vehicles(): BelongsToMany
    {
        return $this->belongsToMany(Vehicle::class, 'collector_vehicle_assignments')
            ->withPivot(['assigned_at', 'released_at', 'notes'])
            ->withTimestamps();
    }

    /** The vehicle assigned right now, if any. */
    public function currentVehicle(): ?Vehicle
    {
        return $this->vehicles()->wherePivotNull('released_at')->latest('collector_vehicle_assignments.assigned_at')->first();
    }

    /** @param Builder<Collector> $query */
    public function scopeAvailable(Builder $query): void
    {
        $query->where('availability_status', CollectorAvailability::Available->value)
            ->where('verification_status', VerificationStatus::Verified->value);
    }
}
