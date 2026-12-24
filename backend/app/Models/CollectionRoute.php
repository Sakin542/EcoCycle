<?php

namespace App\Models;

use App\Enums\RouteStatus;
use App\Models\Concerns\RecordsAudit;
use App\Services\Routing\RouteBroadcaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * One collection round on one service date (STEP 13): an ordered list of existing pickups
 * for a collector and vehicle. route_code (e.g. RT-20270105-4KQ2) is generated.
 *
 * Status, collector, vehicle, timings and the assignment / lifecycle stamps change only
 * through CollectionRouteService and CollectorRouteService, so they are not mass assignable.
 */
class CollectionRoute extends Model
{
    use RecordsAudit;

    protected $fillable = [
        'name',
        'service_date',
        'pickup_time_slot_id',
        'start_label',
        'start_latitude',
        'start_longitude',
        'end_label',
        'end_latitude',
        'end_longitude',
        'planned_start_at',
        'notes',
    ];

    protected $attributes = [
        'status' => 'draft',
    ];

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'status' => RouteStatus::class,
            'start_latitude' => 'decimal:7',
            'start_longitude' => 'decimal:7',
            'end_latitude' => 'decimal:7',
            'end_longitude' => 'decimal:7',
            'planned_start_at' => 'datetime',
            'planned_distance_km' => 'decimal:2',
            'planned_minutes' => 'integer',
            'assigned_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'location_consent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CollectionRoute $route) {
            $route->route_code ??= static::newRouteCode($route->service_date?->format('Ymd') ?? now()->format('Ymd'));
        });
        // Live updates: status, order, assignment, location sharing.
        static::saved(fn (CollectionRoute $r) => app(RouteBroadcaster::class)->touched($r->id, 'route'));
    }

    public static function newRouteCode(string $ymd): string
    {
        do {
            $code = "RT-{$ymd}-".Str::upper(Str::random(4));
        } while (static::query()->where('route_code', $code)->exists());

        return $code;
    }

    public function stops(): HasMany
    {
        return $this->hasMany(CollectionRouteStop::class)->orderBy('position')->orderBy('id');
    }

    public function timeSlot(): BelongsTo
    {
        return $this->belongsTo(PickupTimeSlot::class, 'pickup_time_slot_id');
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class)->withTrashed();
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(RouteTemplate::class, 'route_template_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by')->withTrashed();
    }

    /** The collector's latest shared position (at most one row; never a history). */
    public function livePosition(): HasOne
    {
        return $this->hasOne(RouteLivePosition::class);
    }

    public function hasStart(): bool
    {
        return $this->start_latitude !== null && $this->start_longitude !== null;
    }

    public function hasEnd(): bool
    {
        return $this->end_latitude !== null && $this->end_longitude !== null;
    }

    /** @param Builder<CollectionRoute> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', RouteStatus::activeValues());
    }
}
