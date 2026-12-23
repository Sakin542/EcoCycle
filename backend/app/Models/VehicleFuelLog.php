<?php

namespace App\Models;

use App\Enums\FuelUnit;
use App\Enums\VehicleEnergyType;
use App\Models\Concerns\RecordsAudit;
use App\Services\VehicleBroadcaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A refuel or recharge. total_cost and the void fields are set by the server. Never deleted. */
class VehicleFuelLog extends Model
{
    use RecordsAudit;

    /** km per unit since the previous full tank (computed for lists; never saved). */
    public ?float $kmPerUnit = null;

    protected $fillable = ['filled_at', 'quantity', 'unit_price', 'odometer_km', 'is_full_tank', 'station', 'notes'];

    /** Live updates (STEP 12): every change is pushed to open vehicle pages. */
    protected static function booted(): void
    {
        static::saved(fn (VehicleFuelLog $m) => app(VehicleBroadcaster::class)->touched($m->vehicle_id, 'fuel'));
    }

    protected function casts(): array
    {
        return [
            'filled_at' => 'datetime',
            'energy_type' => VehicleEnergyType::class,
            'unit' => FuelUnit::class,
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'odometer_km' => 'decimal:1',
            'is_full_tank' => 'boolean',
            'voided_at' => 'datetime',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /** @param Builder<VehicleFuelLog> $query */
    public function scopeValid(Builder $query): void
    {
        $query->whereNull('voided_at');
    }
}
