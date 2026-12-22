<?php

namespace App\Models;

use App\Enums\CollectorAvailability;
use App\Enums\VerificationStatus;
use Database\Factories\CollectorFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Operational profile of a Collection Agent user (one per user). */
class Collector extends Model
{
    /** @use HasFactory<CollectorFactory> */
    use HasFactory, SoftDeletes;

    /** user_id and verification_status are set by administrators, not mass assignment. */
    protected $fillable = [
        'employee_code',
        'availability_status',
        'joining_date',
    ];

    protected function casts(): array
    {
        return [
            'availability_status' => CollectorAvailability::class,
            'verification_status' => VerificationStatus::class,
            'joining_date' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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
