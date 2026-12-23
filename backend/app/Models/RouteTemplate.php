<?php

namespace App\Models;

use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A reusable round (STEP 13): the weekdays it runs, its slot, preferred collector and
 * vehicle, start and end point, and the areas it covers. Making a route from it copies these
 * values, so editing a template never changes routes already made.
 */
class RouteTemplate extends Model
{
    use RecordsAudit;

    protected $fillable = [
        'name',
        'weekdays',
        'pickup_time_slot_id',
        'preferred_collector_id',
        'preferred_vehicle_id',
        'start_label',
        'start_latitude',
        'start_longitude',
        'end_label',
        'end_latitude',
        'end_longitude',
        'notes',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'weekdays' => 'array',
            'start_latitude' => 'decimal:7',
            'start_longitude' => 'decimal:7',
            'end_latitude' => 'decimal:7',
            'end_longitude' => 'decimal:7',
            'is_active' => 'boolean',
        ];
    }

    public function areas(): HasMany
    {
        return $this->hasMany(RouteTemplateArea::class)->orderBy('id');
    }

    public function routes(): HasMany
    {
        return $this->hasMany(CollectionRoute::class);
    }

    public function timeSlot(): BelongsTo
    {
        return $this->belongsTo(PickupTimeSlot::class, 'pickup_time_slot_id');
    }

    public function preferredCollector(): BelongsTo
    {
        return $this->belongsTo(Collector::class, 'preferred_collector_id')->withTrashed();
    }

    public function preferredVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'preferred_vehicle_id')->withTrashed();
    }

    public function runsOn(Carbon $date): bool
    {
        return in_array($date->isoWeekday(), array_map('intval', $this->weekdays ?? []), true);
    }
}
