<?php

namespace App\Models;

use App\Enums\MaintenanceStatus;
use App\Enums\VehicleEnergyType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Models\Concerns\RecordsAudit;
use App\Services\VehicleBroadcaster;
use Database\Factories\VehicleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A collection vehicle. Archived = soft deleted (codes and plates stay reserved).
 * current_status, odometer_km and the retired fields are set by the services only.
 * current_latitude / current_longitude are not used yet (Step 13).
 */
class Vehicle extends Model
{
    /** @use HasFactory<VehicleFactory> */
    use HasFactory, RecordsAudit, SoftDeletes;

    /**
     * Computed parts for API responses (document_summary, next_service, availability).
     * A plain property, so they are never saved as columns.
     *
     * @var array<string, mixed>
     */
    public array $computed = [];

    protected $fillable = [
        'vehicle_code',
        'registration_number',
        'chassis_number',
        'vehicle_type',
        'brand',
        'model',
        'manufacture_year',
        'colour',
        'energy_type',
        'capacity',
        'volume_capacity_m3',
        'purchase_date',
        'notes',
    ];

    /** Live updates (STEP 12): every change is pushed to open vehicle pages. */
    protected static function booted(): void
    {
        static::saved(fn (Vehicle $m) => app(VehicleBroadcaster::class)->touched($m->id, 'vehicle'));
        static::deleted(fn (Vehicle $m) => app(VehicleBroadcaster::class)->touched($m->id, 'vehicle'));
        static::restored(fn (Vehicle $m) => app(VehicleBroadcaster::class)->touched($m->id, 'vehicle'));
    }

    protected function casts(): array
    {
        return [
            'vehicle_type' => VehicleType::class,
            'energy_type' => VehicleEnergyType::class,
            'current_status' => VehicleStatus::class,
            'capacity' => 'decimal:2',
            'volume_capacity_m3' => 'decimal:2',
            'odometer_km' => 'decimal:1',
            'manufacture_year' => 'integer',
            'purchase_date' => 'date',
            'retired_at' => 'datetime',
            'current_latitude' => 'decimal:7',
            'current_longitude' => 'decimal:7',
        ];
    }

    public function isManual(): bool
    {
        return $this->energy_type === VehicleEnergyType::Manual;
    }

    public function documents(): HasMany
    {
        return $this->hasMany(VehicleDocument::class);
    }

    public function maintenanceRecords(): HasMany
    {
        return $this->hasMany(VehicleMaintenanceRecord::class);
    }

    public function activeMaintenance(): HasOne
    {
        return $this->hasOne(VehicleMaintenanceRecord::class)->where('status', MaintenanceStatus::InProgress->value);
    }

    public function fuelLogs(): HasMany
    {
        return $this->hasMany(VehicleFuelLog::class);
    }

    public function usageLogs(): HasMany
    {
        return $this->hasMany(VehicleUsageLog::class);
    }

    public function currentAssignment(): HasOne
    {
        return $this->hasOne(CollectorVehicleAssignment::class)->whereNull('released_at')->latestOfMany('assigned_at');
    }

    public function collections(): HasMany
    {
        return $this->hasMany(Collection::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(CollectorVehicleAssignment::class);
    }

    public function collectors(): BelongsToMany
    {
        return $this->belongsToMany(Collector::class, 'collector_vehicle_assignments')
            ->withPivot(['assigned_at', 'released_at', 'notes'])
            ->withTimestamps();
    }

    /** @param Builder<Vehicle> $query */
    public function scopeAvailable(Builder $query): void
    {
        $query->where('current_status', VehicleStatus::Available->value);
    }
}
