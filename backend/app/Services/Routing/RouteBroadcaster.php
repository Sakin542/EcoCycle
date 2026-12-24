<?php

namespace App\Services\Routing;

use App\Events\PickupTrackingChanged;
use App\Events\RouteChanged;
use App\Models\CollectionRequest;
use App\Models\CollectionRoute;
use App\Models\Collector;
use Illuminate\Support\Facades\DB;

/**
 * Real-time collection routes. Collects route changes made during a request and, after the
 * transaction commits (never for a rolled-back change), sends one `route.changed` per route
 * to staff and the route's collector, and one `pickup.tracking` per affected resident (no
 * position or route in it). A WebSocket server that is down never breaks the request.
 */
class RouteBroadcaster
{
    /** @var array<int, array<string, true>> */
    private array $pending = [];

    private bool $scheduled = false;

    public function touched(?int $routeId, string $part): void
    {
        if (! $routeId) {
            return;
        }
        $this->pending[$routeId][$part] = true;
        if (! $this->scheduled) {
            $this->scheduled = true;
            DB::afterCommit(fn () => $this->flush());
        }
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        $this->scheduled = false;

        foreach ($pending as $routeId => $parts) {
            $route = CollectionRoute::query()->with(['stops', 'livePosition'])->find($routeId);
            if (! $route) {
                continue;
            }
            $parts = array_keys($parts);
            $snapshot = [
                'status' => $route->status->value,
                'progress' => app(CollectionRouteService::class)->progress($route),
                'stops' => $route->stops->map(fn ($s) => ['id' => $s->id, 'status' => $s->status->value, 'position' => $s->position,
                    'arrived_at' => $s->arrived_at?->toIso8601String(), 'finished_at' => $s->finished_at?->toIso8601String()])->values()->all(),
                'live_position' => app(CollectorRouteService::class)->livePosition($route),
                'location_sharing' => $route->location_consent_at !== null,
            ];
            $collectorUserId = $route->collector_id ? Collector::withTrashed()->whereKey($route->collector_id)->value('user_id') : null;
            rescue(fn () => event(new RouteChanged($routeId, $parts, $snapshot, $collectorUserId ? (int) $collectorUserId : null)));

            // Residents of the stops (only "refresh"; the tracking endpoint decides what they may see).
            $requestIds = $route->stops->pluck('collection_request_id')->filter()->all();
            $residents = CollectionRequest::withTrashed()->whereKey($requestIds)->pluck('user_id', 'id');
            foreach ($residents as $requestId => $userId) {
                rescue(fn () => event(new PickupTrackingChanged((int) $userId, (int) $requestId)));
            }
        }
    }
}
