<?php

namespace App\Models;

use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use Database\Factories\VehicleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Vehicle extends Model
{
    /** @use HasFactory<VehicleFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'vehicle_code',
        'registration_number',
        'vehicle_type',
        'capacity',
        'current_status',
        'current_latitude',
        'current_longitude',
    ];

    protected function casts(): array
    {
        return [
            'vehicle_type' => VehicleType::class,
            'current_status' => VehicleStatus::class,
            'capacity' => 'decimal:2',
            'current_latitude' => 'decimal:7',
            'current_longitude' => 'decimal:7',
        ];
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
