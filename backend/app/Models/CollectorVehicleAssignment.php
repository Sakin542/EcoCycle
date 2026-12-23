<?php

namespace App\Models;

use App\Services\VehicleBroadcaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** History of which collector drove which vehicle. released_at NULL = current. */
class CollectorVehicleAssignment extends Model
{
    protected $fillable = [
        'collector_id',
        'vehicle_id',
        'assigned_at',
        'released_at',
        'notes',
    ];

    /** Live updates (STEP 12): the vehicle's pages and the collector (also when released) hear about it. */
    protected static function booted(): void
    {
        static::saved(fn (CollectorVehicleAssignment $a) => app(VehicleBroadcaster::class)
            ->touched($a->vehicle_id, 'assignment', Collector::query()->whereKey($a->collector_id)->value('user_id')));
    }

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @param Builder<CollectorVehicleAssignment> $query */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('released_at');
    }
}
