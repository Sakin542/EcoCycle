<?php

namespace App\Models;

use App\Services\Routing\RouteBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The collector's LATEST position on a route in progress (STEP 13): one row per route,
 * overwritten on every update. Deliberately not audited, so no movement history exists
 * anywhere. Deleted when sharing stops, the route ends, or it is older than
 * ecocycle.routes.position_retention_hours (ecocycle:prune-route-positions).
 */
class RouteLivePosition extends Model
{
    protected $fillable = ['latitude', 'longitude', 'accuracy_m', 'recorded_at'];

    protected static function booted(): void
    {
        // Live updates: the collector's position (staff and the collector only).
        static::saved(fn (RouteLivePosition $p) => app(RouteBroadcaster::class)->touched($p->collection_route_id, 'position'));
        static::deleted(fn (RouteLivePosition $p) => app(RouteBroadcaster::class)->touched($p->collection_route_id, 'position'));
    }

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'accuracy_m' => 'decimal:1',
            'recorded_at' => 'datetime',
        ];
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(CollectionRoute::class, 'collection_route_id');
    }
}
