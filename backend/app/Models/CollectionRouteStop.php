<?php

namespace App\Models;

use App\Enums\RouteStopStatus;
use App\Enums\RouteStopType;
use App\Models\Concerns\RecordsAudit;
use App\Services\Routing\RouteBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stop on a route (STEP 13). A pickup stop points at the collection request and, once a
 * collector is assigned, its run (collections). Its status follows the run (RouteStopSync).
 * active_request_id is the request id while the route is active, NULL otherwise; it is
 * unique, so a pickup can never be on two active routes.
 *
 * STEP 16: a "bin" stop empties a smart bin: it points at the bin and its collection task
 * (active_bin_task_id, UNIQUE while the route is active) instead of a pickup.
 */
class CollectionRouteStop extends Model
{
    use RecordsAudit;

    /** Route, request, run, status, times and notice stamps are set by the route services only. */
    protected $fillable = [
        'position',
        'service_minutes',
    ];

    protected $attributes = [
        'stop_type' => 'pickup',
        'status' => 'pending',
    ];

    protected static function booted(): void
    {
        // Live updates: a stop arrived, done, skipped, moved or removed.
        static::saved(fn (CollectionRouteStop $s) => app(RouteBroadcaster::class)->touched($s->collection_route_id, 'stops'));
        static::deleted(fn (CollectionRouteStop $s) => app(RouteBroadcaster::class)->touched($s->collection_route_id, 'stops'));
    }

    protected function casts(): array
    {
        return [
            'stop_type' => RouteStopType::class,
            'status' => RouteStopStatus::class,
            'position' => 'integer',
            'service_minutes' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'planned_arrival_at' => 'datetime',
            'arrived_at' => 'datetime',
            'finished_at' => 'datetime',
            'notified_on_way_at' => 'datetime',
            'notified_near_at' => 'datetime',
        ];
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(CollectionRoute::class, 'collection_route_id');
    }

    public function collectionRequest(): BelongsTo
    {
        return $this->belongsTo(CollectionRequest::class)->withTrashed();
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(Collection::class, 'collection_id');
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class)->withTrashed();
    }

    public function binTask(): BelongsTo
    {
        return $this->belongsTo(SmartBinCollectionTask::class, 'bin_task_id');
    }

    public function isBin(): bool
    {
        return $this->stop_type === RouteStopType::Bin;
    }

    public function hasLocation(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}
