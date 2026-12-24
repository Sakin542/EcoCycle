<?php

namespace App\Services\Routing;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\RouteStatus;
use App\Enums\RouteStopStatus;
use App\Enums\RouteStopType;
use App\Exceptions\ApiException;
use App\Models\Collection as CollectionRun;
use App\Models\CollectionRequest;
use App\Models\CollectionRoute;
use App\Models\CollectionRouteStop;
use App\Models\Collector;
use App\Models\SmartBin;
use App\Models\SmartBinCollectionTask;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\CollectionAssignmentService;
use App\Services\SmartBins\Alerts\BinTaskService;
use App\Services\WorkflowNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff side of collection routes (STEP 13): build a route from scheduled pickups, order it
 * (by hand or with RouteOptimizer), assign it, follow it and cancel it.
 *
 * A route groups EXISTING pickups. Assignment goes through CollectionAssignmentService for
 * every stop, so collector limits, vehicle type, capacity, documents and availability are
 * checked exactly as for a single pickup; collector_id / vehicle_id of a run are never written
 * here. Assignment is all or nothing: one failing stop rolls the whole route back and the
 * answer lists every failing pickup and why.
 */
class CollectionRouteService
{
    /** Pickup statuses that may be put on a route. */
    private const ROUTABLE = [CollectionRequestStatus::Scheduled, CollectionRequestStatus::Assigned];

    public function __construct(
        private readonly CollectionAssignmentService $assignments,
        private readonly RouteOptimizer $optimizer,
        private readonly RouteTimingService $timing,
        private readonly WorkflowNotifier $notifier,
    ) {}

    // ---------------------------------------------------------------- queries

    /** @param array<string, mixed> $filters */
    public function paginate(array $filters): LengthAwarePaginator
    {
        return CollectionRoute::query()
            ->with(['collector.user', 'vehicle', 'timeSlot'])
            ->withCount(['stops', 'stops as done_stops_count' => fn ($q) => $q->where('status', RouteStopStatus::Done->value),
                'stops as skipped_stops_count' => fn ($q) => $q->where('status', RouteStopStatus::Skipped->value)])
            ->when($filters['date'] ?? null, fn ($q, $d) => $q->whereDate('service_date', $d))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('service_date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('service_date', '<=', $d))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->whereIn('status', (array) $s))
            ->when($filters['collector_id'] ?? null, fn ($q, $c) => $q->where('collector_id', $c))
            ->when($filters['search'] ?? null, function ($q, $search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('route_code', 'like', $like)->orWhere('name', 'like', $like));
            })
            ->orderByDesc('service_date')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? config('ecocycle.pagination.default_per_page')));
    }

    public function loadDetail(CollectionRoute $route): CollectionRoute
    {
        return $route->load([
            'collector.user', 'vehicle', 'timeSlot', 'template', 'creator', 'assigner', 'livePosition',
            'stops' => fn ($q) => $q->with(['collectionRequest' => fn ($r) => $r->with(['address', 'category', 'item', 'timeSlot', 'user']), 'run', 'smartBin.category', 'smartBin.openOverflow', 'binTask']),
        ]);
    }

    /**
     * Scheduled (or assigned, not yet started) pickups on a date that are on no active route.
     *
     * @return Collection<int, CollectionRequest>
     */
    public function unrouted(string $date, ?int $slotId = null, ?string $area = null): Collection
    {
        return $this->unroutedQuery($date, $slotId, $area)
            ->with(['address', 'category', 'timeSlot', 'user', 'latestCollection.collector.user'])
            ->orderBy('pickup_time_slot_id')->orderBy('id')
            ->limit(500)->get();
    }

    /** @return Builder<CollectionRequest> */
    public function unroutedQuery(string $date, ?int $slotId = null, ?string $area = null): Builder
    {
        return CollectionRequest::query()
            ->whereIn('status', array_map(fn ($s) => $s->value, self::ROUTABLE))
            ->whereDate('requested_date', $date)
            ->when($slotId, fn ($q) => $q->where('pickup_time_slot_id', $slotId))
            ->whereNotIn('id', CollectionRouteStop::query()->whereNotNull('active_request_id')->select('active_request_id'))
            // A run already on its way can't be planned any more.
            ->whereDoesntHave('collections', fn ($c) => $c->whereIn('collection_status', [CollectionStatus::EnRoute->value, CollectionStatus::Arrived->value, CollectionStatus::Collecting->value]))
            ->when($area, function ($q) use ($area) {
                $like = '%'.addcslashes($area, '%_\\').'%';
                $q->whereHas('address', fn ($a) => $a->withTrashed()->where(fn ($w) => $w->where('district', 'like', $like)->orWhere('upazila', 'like', $like)->orWhere('area', 'like', $like)));
            });
    }

    // ---------------------------------------------------------------- build

    /** @param array<string, mixed> $data validated StoreCollectionRouteRequest data */
    public function create(User $actor, array $data, ?int $templateId = null): CollectionRoute
    {
        $route = DB::transaction(function () use ($actor, $data, $templateId) {
            $route = new CollectionRoute($this->routeFields($data));
            $route->forceFill([
                'collector_id' => $this->collectorId($data['collector_id'] ?? null),
                'vehicle_id' => $this->vehicleId($data['vehicle_id'] ?? null),
                'route_template_id' => $templateId,
                'created_by' => $actor->id,
            ])->save();

            $this->addStops($route, array_map('intval', $data['collection_request_ids'] ?? []));
            $this->timing->apply($route);

            return $route;
        });

        return $route->refresh();
    }

    /**
     * Details, stops to add and stops to remove. Draft and assigned routes only; a route in
     * progress can only have its pending stops reordered. Stops added to an ASSIGNED route
     * are assigned to its collector at once (all or nothing).
     *
     * @param  array<string, mixed>  $data  validated UpdateCollectionRouteRequest data
     */
    public function update(CollectionRoute $route, User $actor, array $data): CollectionRoute
    {
        $notices = [];
        DB::transaction(function () use ($route, $actor, $data, &$notices) {
            $route = $this->lock($route);
            if (! $route->status->isEditable()) {
                throw new ApiException("A route that is {$route->status->label()} can't be changed".($route->status === RouteStatus::InProgress ? '; only its pending stops can be reordered.' : '.'), 409);
            }

            $fields = $this->routeFields($data, $route);
            $movesDay = (isset($fields['service_date']) && $fields['service_date'] !== $route->service_date->toDateString())
                || (array_key_exists('pickup_time_slot_id', $fields) && $fields['pickup_time_slot_id'] !== $route->pickup_time_slot_id);
            if ($movesDay && $route->status !== RouteStatus::Draft) {
                throw ValidationException::withMessages(['service_date' => 'The date and slot of an assigned route can\'t change. Cancel it and build a new one.']);
            }
            foreach (['collector_id', 'vehicle_id'] as $key) {
                if (array_key_exists($key, $data) && $route->status === RouteStatus::Assigned && (int) $data[$key] !== (int) $route->{$key}) {
                    throw ValidationException::withMessages([$key => 'Use "assign" to give an assigned route another collector or vehicle, so every pickup is checked again.']);
                }
            }
            $route->fill($fields);
            if ($route->status === RouteStatus::Draft) {
                $route->forceFill([
                    'collector_id' => array_key_exists('collector_id', $data) ? $this->collectorId($data['collector_id']) : $route->collector_id,
                    'vehicle_id' => array_key_exists('vehicle_id', $data) ? $this->vehicleId($data['vehicle_id']) : $route->vehicle_id,
                ]);
            }
            $route->save();

            if (! empty($data['remove_stop_ids'])) {
                $route->stops()->whereIn('id', $data['remove_stop_ids'])->get()->each(function (CollectionRouteStop $stop) {
                    // STEP 16: a bin stop gives its task back, to be planned again.
                    if ($stop->isBin()) {
                        app(BinTaskService::class)->releaseStop($stop);
                    }
                    $stop->delete();
                });
                $this->renumber($route);
            }
            if ($movesDay) {
                // Every remaining stop must still be on that date and slot.
                $wrong = $route->stops()->with('collectionRequest')->get()->reject->isBin()->filter(fn ($s) => ! app(RouteStopSync::class)->fits($route, $s->collectionRequest?->requested_date, $s->collectionRequest?->pickup_time_slot_id));
                if ($wrong->isNotEmpty()) {
                    throw ValidationException::withMessages(['service_date' => 'Remove these pickups first; they are booked for another date or slot: '.$wrong->map(fn ($s) => $s->collectionRequest?->request_code)->implode(', ').'.']);
                }
                // STEP 16: bin tasks on the route move with it.
                SmartBinCollectionTask::query()->whereIn('route_stop_id', $route->stops()->where('stop_type', RouteStopType::Bin->value)->select('id'))
                    ->update(['planned_date' => $route->service_date->toDateString(), 'pickup_time_slot_id' => $route->pickup_time_slot_id, 'updated_at' => now()]);
            }
            if (! empty($data['add_request_ids'])) {
                $added = $this->addStops($route, array_map('intval', $data['add_request_ids']));
                if ($route->status === RouteStatus::Assigned) {
                    $notices = $this->assignStops($route, $actor, $added);
                }
            }
            $this->timing->apply($route);
        });
        foreach ($notices as $notice) {
            $notice();
        }

        return $route->refresh();
    }

    /**
     * New stop order (every stop id once). Locations missing go last. In progress, stops that
     * are no longer pending keep their place; only pending ones move.
     *
     * @param  list<int>  $stopIds
     */
    public function reorder(CollectionRoute $route, array $stopIds): CollectionRoute
    {
        DB::transaction(function () use ($route, $stopIds) {
            $route = $this->lock($route);
            if (! $route->status->isActive()) {
                throw new ApiException("A {$route->status->label()} route can't be reordered.", 409);
            }
            $stops = $route->stops()->lockForUpdate()->get();
            $ids = array_map('intval', $stopIds);
            if (count($ids) !== $stops->count() || array_diff($stops->pluck('id')->all(), $ids) !== [] || count(array_unique($ids)) !== count($ids)) {
                throw ValidationException::withMessages(['stop_ids' => 'Send every stop of the route exactly once, in the new order.']);
            }

            $byId = $stops->keyBy('id');
            $ordered = collect($ids)->map(fn ($id) => $byId[$id]);
            // Stops without a location always come last (their order among themselves is kept).
            $ordered = $ordered->filter->hasLocation()->concat($ordered->reject->hasLocation())->values();

            if ($route->status === RouteStatus::InProgress) {
                foreach ($stops->values() as $i => $old) {
                    if ($old->status !== RouteStopStatus::Pending && $ordered[$i]->id !== $old->id) {
                        throw ValidationException::withMessages(['stop_ids' => 'On a route in progress only pending stops can move; finished and current stops keep their place.']);
                    }
                }
            }

            foreach ($ordered as $i => $stop) {
                if ($stop->position !== $i + 1) {
                    $stop->forceFill(['position' => $i + 1])->save();
                }
            }
            $this->timing->apply($route);
        });

        return $route->refresh();
    }

    /**
     * What the optimizer suggests, without saving: the proposed order, distance before and
     * after, and the arrival estimates. Staff accept it by sending the order to reorder().
     *
     * @return array<string, mixed>
     */
    public function optimizePreview(CollectionRoute $route): array
    {
        if (! $route->status->isActive()) {
            throw new ApiException("A {$route->status->label()} route can't be optimised.", 409);
        }
        $stops = $route->stops()->with('collectionRequest.timeSlot')->get();
        $inProgress = $route->status === RouteStatus::InProgress;

        // Fixed: stops already worked on (in progress). Movable: pending stops with a location.
        $fixed = $inProgress ? $stops->filter(fn ($s) => $s->status !== RouteStopStatus::Pending)->values() : collect();
        $movable = $stops->filter(fn ($s) => ! $fixed->contains('id', $s->id) && $s->hasLocation())->values();
        $missing = $stops->filter(fn ($s) => ! $fixed->contains('id', $s->id) && ! $s->hasLocation())->values();

        $lastFixed = $fixed->filter->hasLocation()->last();
        $start = $lastFixed ? [(float) $lastFixed->latitude, (float) $lastFixed->longitude]
            : ($route->hasStart() ? [(float) $route->start_latitude, (float) $route->start_longitude] : null);
        $end = $route->hasEnd() ? [(float) $route->end_latitude, (float) $route->end_longitude] : null;

        $result = $this->optimizer->optimize($start, $end, $movable->map(fn ($s) => ['key' => $s->id, 'lat' => (float) $s->latitude, 'lng' => (float) $s->longitude])->all());

        $byId = $stops->keyBy('id');
        $proposed = $fixed->concat(collect($result['order'])->map(fn ($id) => $byId[$id]))->concat($missing)->values();
        $currentPlan = $this->timing->plan($route, $inProgress ? $stops->where('status', RouteStopStatus::Pending)->values() : $stops, $inProgress && $start ? $start : null, $inProgress ? now() : null);
        $plan = $this->timing->plan($route, $inProgress ? $proposed->where('status', RouteStopStatus::Pending)->values() : $proposed, $inProgress && $start ? $start : null, $inProgress ? now() : null);

        return [
            'estimate' => true,
            'note' => 'Estimates from straight-line distance × '.config('ecocycle.routes.road_factor').' at '.config('ecocycle.routes.average_speed_kmh').' km/h; real roads and traffic are not used.',
            'improved' => $result['improved'],
            'before' => ['distance_km' => round($result['before_km'], 2), 'minutes' => $currentPlan['minutes']],
            'after' => ['distance_km' => round($result['after_km'], 2), 'minutes' => $result['improved'] ? $plan['minutes'] : $currentPlan['minutes']],
            'stop_ids' => $proposed->pluck('id')->values(),
            'stops' => $proposed->map(fn ($s) => [
                'id' => $s->id,
                'request_code' => $s->collectionRequest?->request_code,
                'stop_type' => $s->stop_type?->value,
                'bin_code' => $s->isBin() ? SmartBin::withTrashed()->whereKey($s->smart_bin_id)->value('bin_code') : null,
                'location_missing' => ! $s->hasLocation(),
                'planned_arrival_at' => ($plan['stops'][$s->id]['arrival'] ?? null)?->toIso8601String(),
                'warnings' => $plan['stops'][$s->id]['warnings'] ?? [],
            ])->values(),
        ];
    }

    // ---------------------------------------------------------------- assign

    /**
     * Gives the route (and every pickup on it) to a collector and vehicle, through
     * CollectionAssignmentService. All or nothing; reassigning an assigned route checks every
     * pickup again for the new collector or vehicle.
     */
    public function assign(CollectionRoute $route, User $actor, ?int $collectorId, ?int $vehicleId, ?string $notes = null): CollectionRoute
    {
        $notices = DB::transaction(function () use ($route, $actor, $collectorId, $vehicleId) {
            $route = $this->lock($route);
            if (! $route->status->isEditable()) {
                throw new ApiException("A route that is {$route->status->label()} can't be assigned.", 409);
            }
            $collectorId ??= $route->collector_id;
            $vehicleId ??= $route->vehicle_id;
            if (! $collectorId) {
                throw ValidationException::withMessages(['collector_id' => 'Choose the collector for this route.']);
            }
            if (! $vehicleId) {
                throw ValidationException::withMessages(['vehicle_id' => 'Choose the vehicle for this route.']);
            }
            $stops = $route->stops()->get();
            if ($stops->isEmpty()) {
                throw ValidationException::withMessages(['stops' => 'Add at least one pickup or bin before assigning the route.']);
            }

            $route->forceFill(['collector_id' => $this->collectorId($collectorId), 'vehicle_id' => $this->vehicleId($vehicleId)])->save();
            $notices = $this->assignStops($route, $actor, $stops);

            $first = $route->status === RouteStatus::Draft;
            $route->forceFill(['status' => RouteStatus::Assigned, 'assigned_by' => $actor->id, 'assigned_at' => now()])->save();
            $this->timing->apply($route);

            $collectorUser = Collector::query()->with('user')->find($route->collector_id)?->user;
            $notices[] = fn () => $this->notifier->send($collectorUser, $route, $first ? 'route_assigned' : 'route_reassigned', 'Collection route assigned to you.',
                "you have route {$route->route_code} with {$stops->count()} stops on {$route->service_date->format('D j M Y')}. Open it on your phone on the day.",
                "/collector/routes/{$route->id}", email: false, dedupeKey: "route_assigned:{$route->collector_id}");

            return $notices;
        });
        foreach ($notices as $notice) {
            $notice();
        }

        return $route->refresh();
    }

    /** Staff cancel. Pickups stay as they are (assigned pickups keep their collector). */
    public function cancel(CollectionRoute $route, User $actor, string $reason): CollectionRoute
    {
        $collectorUser = null;
        DB::transaction(function () use ($route, $reason, &$collectorUser) {
            $route = $this->lock($route);
            if (! $route->status->isActive()) {
                throw new ApiException("A {$route->status->label()} route can't be cancelled.", 409);
            }
            $wasShared = $route->status !== RouteStatus::Draft;
            $route->forceFill(['status' => RouteStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_reason' => $reason, 'location_consent_at' => null])->save();
            $this->release($route);
            if ($wasShared) {
                $collectorUser = Collector::query()->with('user')->find($route->collector_id)?->user;
            }
        });
        $route->refresh();
        $this->notifier->send($collectorUser, $route, 'route_cancelled', 'Route cancelled.',
            "route {$route->route_code} on {$route->service_date->format('D j M Y')} was cancelled. Your pickups stay in My pickups.", "/collector/routes/{$route->id}", $reason, email: false);

        return $route;
    }

    /**
     * Stops done, skipped and left, percent and delay (minutes behind the plan; 0 when on time).
     *
     * @return array<string, mixed>
     */
    public function progress(CollectionRoute $route): array
    {
        $stops = $route->relationLoaded('stops') ? $route->stops : $route->stops()->get();
        $total = $stops->count();
        $done = $stops->where('status', RouteStopStatus::Done)->count();
        $skipped = $stops->where('status', RouteStopStatus::Skipped)->count();
        $finished = $done + $skipped;

        $delay = 0;
        if ($route->status === RouteStatus::InProgress) {
            $next = $stops->first(fn ($s) => $s->status === RouteStopStatus::Pending && $s->planned_arrival_at);
            if ($next && now()->gt($next->planned_arrival_at)) {
                $delay = (int) floor($next->planned_arrival_at->diffInMinutes(now()));
            }
        }
        $last = $stops->filter(fn ($s) => $s->arrived_at && $s->planned_arrival_at)->sortBy('arrived_at')->last();
        if ($last) {
            $delay = max($delay, (int) round(($last->arrived_at->getTimestamp() - $last->planned_arrival_at->getTimestamp()) / 60));
        }

        return [
            'total' => $total,
            'done' => $done,
            'skipped' => $skipped,
            'left' => $total - $finished,
            'percent' => $total ? (int) round($finished / $total * 100) : 0,
            'delay_minutes' => max(0, $delay),
        ];
    }

    // -------------------------------------------------------------- helpers

    /**
     * Adds pickups as stops (all or nothing). Each must be scheduled or assigned, on the
     * route's date (and slot), not already on an active route, and not already on the way.
     *
     * @param  list<int>  $requestIds
     * @return Collection<int, CollectionRouteStop>
     */
    private function addStops(CollectionRoute $route, array $requestIds): Collection
    {
        $requestIds = array_values(array_unique($requestIds));
        if ($requestIds === []) {
            return collect();
        }
        $max = (int) config('ecocycle.routes.max_stops');
        $existing = $route->stops()->count();
        if ($existing + count($requestIds) > $max) {
            throw ValidationException::withMessages(['collection_request_ids' => "A route can have at most {$max} stops."]);
        }

        $requests = CollectionRequest::query()->whereIn('id', $requestIds)->with('address')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $taken = CollectionRouteStop::query()->whereIn('active_request_id', $requestIds)->with('route:id,route_code')->get()->keyBy('active_request_id');
        $errors = [];
        foreach ($requestIds as $id) {
            $r = $requests[$id] ?? null;
            $key = "collection_request_ids.{$id}";
            if (! $r) {
                $errors[$key] = "Pickup #{$id} does not exist.";
            } elseif (isset($taken[$id])) {
                $errors[$key] = "{$r->request_code} is already on route {$taken[$id]->route?->route_code}.";
            } elseif (! in_array($r->status, self::ROUTABLE, true)) {
                $errors[$key] = "{$r->request_code} is {$r->status->label()}; only scheduled or assigned pickups can be routed.";
            } elseif (! app(RouteStopSync::class)->fits($route, $r->requested_date, $r->pickup_time_slot_id)) {
                $errors[$key] = "{$r->request_code} is booked for another date or slot.";
            } elseif ($r->collections()->whereIn('collection_status', [CollectionStatus::EnRoute->value, CollectionStatus::Arrived->value, CollectionStatus::Collecting->value])->exists()) {
                $errors[$key] = "{$r->request_code} is already being collected.";
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $position = $existing;
        $added = collect();
        try {
            foreach ($requestIds as $id) {
                $r = $requests[$id];
                $stop = new CollectionRouteStop(['position' => ++$position, 'service_minutes' => (int) config('ecocycle.routes.service_minutes')]);
                $stop->forceFill([
                    'collection_route_id' => $route->id,
                    'collection_request_id' => $r->id,
                    'active_request_id' => $r->id,
                    'collection_id' => $r->collections()->whereIn('collection_status', CollectionStatus::activeValues())->latest('id')->value('id'),
                    'latitude' => $r->address?->latitude,
                    'longitude' => $r->address?->longitude,
                    'status' => RouteStopStatus::Pending,
                ])->save();
                $added->push($stop);
            }
        } catch (UniqueConstraintViolationException) {
            // Another staff member put one of these pickups on a route at the same moment.
            throw ValidationException::withMessages(['collection_request_ids' => 'One of these pickups was just added to another route. Refresh the list and try again.']);
        }

        // Pickups without a location go last.
        $this->renumber($route);

        return $added;
    }

    /**
     * Runs CollectionAssignmentService for each stop inside the current transaction. Each stop
     * gets its own savepoint so every failure can be reported; any failure fails them all.
     *
     * @param  Collection<int, CollectionRouteStop>  $stops
     * @return list<\Closure>
     */
    private function assignStops(CollectionRoute $route, User $actor, Collection $stops): array
    {
        $notices = [];
        $errors = [];

        RouteStopSync::paused(function () use ($route, $actor, $stops, &$notices, &$errors) {
            foreach ($stops->reject->isBin() as $stop) {
                $request = CollectionRequest::query()->find($stop->collection_request_id);
                $run = CollectionRun::query()->where('collection_request_id', $request->id)->whereIn('collection_status', CollectionStatus::activeValues())->latest('id')->first();
                if ($run && $run->collector_id === $route->collector_id && $run->vehicle_id === $route->vehicle_id) {
                    $stop->forceFill(['collection_id' => $run->id])->save();

                    continue;
                }
                try {
                    $notices = array_merge($notices, DB::transaction(fn () => $this->assignments->assignLocked($request, $actor, $route->collector_id, $route->vehicle_id, "Route {$route->route_code}")));
                    $stop->forceFill(['collection_id' => CollectionRun::query()->where('collection_request_id', $request->id)->whereIn('collection_status', CollectionStatus::activeValues())->latest('id')->value('id')])->save();
                } catch (ValidationException $e) {
                    $errors["stops.{$stop->id}"] = "{$request->request_code}: ".collect($e->errors())->flatten()->first();
                }
            }
        });

        // STEP 16: bin stops are checked (collector limits, vehicle, load with the pickups) and planned.
        $errors += app(BinTaskService::class)->planRouteStops($route);

        if ($errors) {
            throw ValidationException::withMessages($errors + ['stops' => count($errors).' of '.$stops->count().' stops could not be assigned, so nothing was changed.']);
        }

        return $notices;
    }

    /** Positions 1..n, stops without a location last. */
    private function renumber(CollectionRoute $route): void
    {
        $stops = $route->stops()->get();
        $ordered = $stops->filter->hasLocation()->concat($stops->reject->hasLocation())->values();
        foreach ($ordered as $i => $stop) {
            if ($stop->position !== $i + 1) {
                $stop->forceFill(['position' => $i + 1])->save();
            }
        }
    }

    /** A finished or cancelled route lets its pickups go and forgets the live position. */
    public function release(CollectionRoute $route): void
    {
        // STEP 16: bin tasks still waiting on this route can be planned again.
        CollectionRouteStop::query()->where('collection_route_id', $route->id)->where('stop_type', RouteStopType::Bin->value)->whereNotNull('active_bin_task_id')
            ->get()->each(fn (CollectionRouteStop $stop) => app(BinTaskService::class)->releaseStop($stop));
        CollectionRouteStop::query()->where('collection_route_id', $route->id)->whereNotNull('active_request_id')->update(['active_request_id' => null, 'updated_at' => now()]);
        $route->livePosition()->delete();
    }

    private function lock(CollectionRoute $route): CollectionRoute
    {
        return CollectionRoute::query()->lockForUpdate()->findOrFail($route->id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function routeFields(array $data, ?CollectionRoute $route = null): array
    {
        $fields = array_intersect_key($data, array_flip([
            'name', 'service_date', 'pickup_time_slot_id', 'start_label', 'start_latitude', 'start_longitude',
            'end_label', 'end_latitude', 'end_longitude', 'notes',
        ]));
        if (array_key_exists('planned_start_at', $data)) {
            $fields['planned_start_at'] = $data['planned_start_at'] ? Carbon::parse($data['planned_start_at'], config('ecocycle.collection.timezone'))->setTimezone(config('app.timezone')) : null;
        }
        if (isset($fields['pickup_time_slot_id'])) {
            $fields['pickup_time_slot_id'] = (int) $fields['pickup_time_slot_id'] ?: null;
        }
        if (! $route && empty($fields['name'])) {
            $fields['name'] = 'Route '.Carbon::parse($data['service_date'])->format('j M');
        }

        return $fields;
    }

    private function collectorId(mixed $id): ?int
    {
        if (! $id) {
            return null;
        }
        if (! Collector::query()->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['collector_id' => 'This collector does not exist.']);
        }

        return (int) $id;
    }

    private function vehicleId(mixed $id): ?int
    {
        if (! $id) {
            return null;
        }
        if (! Vehicle::query()->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['vehicle_id' => 'This vehicle does not exist.']);
        }

        return (int) $id;
    }
}
