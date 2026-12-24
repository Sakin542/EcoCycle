<?php

namespace App\Services\Routing;

use App\Contracts\RouteDistanceCalculator;
use App\Enums\BinTaskStatus;
use App\Enums\CollectionStatus;
use App\Enums\RouteStatus;
use App\Enums\RouteStopStatus;
use App\Exceptions\ApiException;
use App\Models\Collection as CollectionRun;
use App\Models\CollectionRequest;
use App\Models\CollectionRoute;
use App\Models\CollectionRouteStop;
use App\Models\Collector;
use App\Models\RouteLivePosition;
use App\Models\SmartBinCollectionTask;
use App\Models\User;
use App\Services\CollectionAssignmentService;
use App\Services\CollectionRequestService;
use App\Services\SmartBins\Alerts\BinTaskService;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * The collector's side of a route (STEP 13), and the resident's tracking card.
 *
 * Every stop button goes through CollectionAssignmentService::collectorUpdate() / complete(),
 * the same STEP 10 / 11 status flow and proof rules as a single pickup; the stop then follows
 * the run (RouteStopSync). There is no second status flow here.
 *
 * Live location: only the latest position is stored, only from the assigned collector, only
 * while the route is in progress and after they agreed; it is deleted on stop, finish or cancel.
 */
class CollectorRouteService
{
    public function __construct(
        private readonly CollectionAssignmentService $assignments,
        private readonly CollectionRequestService $requests,
        private readonly CollectionRouteService $routes,
        private readonly RouteTimingService $timing,
        private readonly RouteDistanceCalculator $distance,
    ) {}

    /** @param array<string, mixed> $filters */
    public function paginateFor(Collector $collector, array $filters): LengthAwarePaginator
    {
        $today = Carbon::now(config('ecocycle.collection.timezone'))->toDateString();
        $scope = $filters['scope'] ?? 'today';

        return CollectionRoute::query()
            ->where('collector_id', $collector->id)
            ->whereIn('status', $scope === 'history' ? [RouteStatus::Completed->value, RouteStatus::Cancelled->value] : [RouteStatus::Assigned->value, RouteStatus::InProgress->value])
            ->when($scope === 'today', fn ($q) => $q->where(fn ($w) => $w->whereDate('service_date', $today)->orWhere('status', RouteStatus::InProgress->value)))
            ->when($scope === 'upcoming', fn ($q) => $q->whereDate('service_date', '>', $today))
            ->with(['vehicle', 'timeSlot'])
            ->withCount(['stops', 'stops as done_stops_count' => fn ($q) => $q->whereIn('status', [RouteStopStatus::Done->value, RouteStopStatus::Skipped->value])])
            ->orderBy($scope === 'history' ? 'service_date' : 'service_date', $scope === 'history' ? 'desc' : 'asc')->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /** Assigned → in progress, on the service day. The first stop's run is set "on the way". */
    public function start(CollectionRoute $route, User $user): CollectionRoute
    {
        DB::transaction(function () use ($route) {
            $route = CollectionRoute::query()->lockForUpdate()->findOrFail($route->id);
            if ($route->status !== RouteStatus::Assigned) {
                throw new ApiException("This route is {$route->status->label()} and can't be started.", 409);
            }
            $today = Carbon::now(config('ecocycle.collection.timezone'))->toDateString();
            if ($route->service_date->toDateString() > $today) {
                throw ValidationException::withMessages(['route' => 'This route is planned for '.$route->service_date->format('j M Y').'. It can\'t be started earlier.']);
            }
            $route->forceFill(['status' => RouteStatus::InProgress, 'started_at' => now()])->save();
        });
        $this->advance($route, $user);

        return $route->refresh();
    }

    /**
     * One stop button: on_my_way, arrived, collected / partial (weight + proof photo, as in
     * STEP 11), or skip (with a reason, recorded as a missed pickup). Stops may be worked in
     * any order; a later step implies the earlier ones (arrived implies on the way).
     *
     * @param  array<string, mixed>  $data
     */
    public function stopAction(CollectionRoute $route, CollectionRouteStop $stop, User $user, string $action, array $data, ?UploadedFile $photo = null): CollectionRoute
    {
        $route->refresh();
        $stop->refresh();
        if ($stop->collection_route_id !== $route->id) {
            abort(404);
        }
        if ($route->status !== RouteStatus::InProgress) {
            throw new ApiException('Start the route first.', 409);
        }
        if (! $stop->status->isOpen() && ! ($action === 'collected' && $stop->status === RouteStopStatus::Done)) {
            throw new ApiException("This stop is already {$stop->status->label()}.", 409);
        }
        if ($stop->isBin()) {
            $this->binStopAction($stop, $user, $action, $data, $photo);
            if (in_array($action, ['collected', 'partial', 'skip'], true)) {
                $this->advance($route, $user);
            }

            return $route->refresh();
        }
        $run = $stop->collection_id ? CollectionRun::query()->find($stop->collection_id) : null;
        if (! $run) {
            throw new ApiException('This stop has no pickup run. Ask staff to assign the route again.', 409);
        }

        $onTheWay = function () use (&$run, $user) {
            if (in_array($run->collection_status, [CollectionStatus::Assigned, CollectionStatus::Scheduled], true)) {
                $run = $this->assignments->collectorUpdate($run, $user, ['status' => CollectionStatus::EnRoute->value]);
            }
        };

        switch ($action) {
            case 'on_my_way':
                $onTheWay();
                break;
            case 'arrived':
                $onTheWay();
                if (in_array($run->collection_status, [CollectionStatus::EnRoute], true)) {
                    $this->assignments->collectorUpdate($run, $user, ['status' => CollectionStatus::Arrived->value] + array_intersect_key($data, array_flip(['latitude', 'longitude'])));
                }
                break;
            case 'collected':
            case 'partial':
                if (! $photo) {
                    throw ValidationException::withMessages(['photo' => 'Take a photo of the collected waste.']);
                }
                $onTheWay();
                $this->assignments->complete($run->refresh(), $user, ['partial' => $action === 'partial'] + $data, $photo);
                break;
            case 'skip':
                if (blank($data['reason'] ?? null)) {
                    throw ValidationException::withMessages(['reason' => 'Say why this stop is skipped; the resident is told.']);
                }
                $this->assignments->collectorUpdate($run, $user, ['status' => CollectionStatus::Missed->value, 'failure_reason' => $data['reason']]);
                break;
            default:
                throw ValidationException::withMessages(['action' => 'Unknown action.']);
        }

        if (in_array($action, ['collected', 'partial', 'skip'], true)) {
            $this->advance($route, $user);
        }

        return $route->refresh();
    }

    /**
     * Finishes the route. Every stop still open needs a reason (it is recorded as missed, the
     * resident is told); a stop being collected right now must be completed first.
     *
     * @param  array<int|string, string>  $reasons  stop id => reason
     */
    public function finish(CollectionRoute $route, User $user, array $reasons): CollectionRoute
    {
        $route->refresh();
        if ($route->status !== RouteStatus::InProgress) {
            throw new ApiException("This route is {$route->status->label()}.", 409);
        }
        $open = $route->stops()->with(['collectionRequest:id,request_code', 'smartBin:id,bin_code'])->get()->filter(fn ($s) => $s->status->isOpen());
        $errors = [];
        foreach ($open->filter->isBin() as $stop) {
            if (blank($reasons[$stop->id] ?? null)) {
                $errors["reasons.{$stop->id}"] = "Bin {$stop->smartBin?->bin_code} is not emptied. Give a reason.";
            }
        }
        foreach ($open->reject->isBin() as $stop) {
            $run = $stop->collection_id ? CollectionRun::query()->find($stop->collection_id) : null;
            if ($run?->collection_status === CollectionStatus::Collecting) {
                $errors["reasons.{$stop->id}"] = "{$stop->collectionRequest?->request_code} is being collected. Record it as collected first.";
            } elseif (blank($reasons[$stop->id] ?? null)) {
                $errors["reasons.{$stop->id}"] = "{$stop->collectionRequest?->request_code} is not done. Give a reason to skip it.";
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($open->filter->isBin() as $stop) {
            // STEP 16: an unvisited bin: the task fails with the reason; the alert stays open.
            $task = $stop->bin_task_id ? SmartBinCollectionTask::query()->find($stop->bin_task_id) : null;
            if ($task && in_array($task->status, [BinTaskStatus::Planned, BinTaskStatus::InProgress], true)) {
                $this->binTasks()->fail($task, $user, $reasons[$stop->id]);
            } else {
                $stop->forceFill(['status' => RouteStopStatus::Skipped, 'finished_at' => now(), 'skip_reason' => $reasons[$stop->id]])->save();
            }
        }
        foreach ($open->reject->isBin() as $stop) {
            $run = $stop->collection_id ? CollectionRun::query()->find($stop->collection_id) : null;
            if ($run && $run->collection_status->collectorCanMoveTo(CollectionStatus::Missed)) {
                $this->assignments->collectorUpdate($run, $user, ['status' => CollectionStatus::Missed->value, 'failure_reason' => $reasons[$stop->id]]);
            } else {
                // No live run any more (e.g. staff closed it): mark only the stop.
                $stop->forceFill(['status' => RouteStopStatus::Skipped, 'finished_at' => now(), 'skip_reason' => $reasons[$stop->id]])->save();
            }
        }

        DB::transaction(function () use ($route) {
            $route = CollectionRoute::query()->lockForUpdate()->findOrFail($route->id);
            $route->forceFill(['status' => RouteStatus::Completed, 'completed_at' => now(), 'location_consent_at' => null])->save();
            $this->routes->release($route);
        });

        return $route->refresh();
    }

    // ------------------------------------------------------------ live location

    /**
     * Stores the collector's latest position (one row, overwritten). Refused: route not in
     * progress, no consent, an old or future time, poor accuracy, outside Bangladesh, or
     * sooner than position_min_interval_seconds after the last one. Then tells the resident of
     * the next stop, once, when the collector is about near_notice_minutes away.
     *
     * @param  array{latitude: float, longitude: float, accuracy?: ?float, recorded_at: string, consent: bool}  $data
     * @return array{stored: bool, position: ?RouteLivePosition}
     */
    public function recordPosition(CollectionRoute $route, array $data): array
    {
        $config = config('ecocycle.routes');
        $recorded = Carbon::parse($data['recorded_at']);
        $route->refresh();

        if ($route->status !== RouteStatus::InProgress) {
            throw new ApiException('Location can only be shared while the route is in progress.', 409);
        }
        if ($recorded->gt(now()->addMinute()) || $recorded->lt(now()->subSeconds($config['position_max_age_seconds']))) {
            throw ValidationException::withMessages(['recorded_at' => 'This position is too old (or from the future). Send a fresh one.']);
        }
        if (isset($data['accuracy']) && (float) $data['accuracy'] > $config['position_max_accuracy_m']) {
            throw ValidationException::withMessages(['accuracy' => "The position is not precise enough (±{$data['accuracy']} m; at most ±{$config['position_max_accuracy_m']} m)."]);
        }
        [$south, $west, $north, $east] = $config['bangladesh_bounds'];
        if ($data['latitude'] < $south || $data['latitude'] > $north || $data['longitude'] < $west || $data['longitude'] > $east) {
            throw ValidationException::withMessages(['latitude' => 'This position is outside Bangladesh.']);
        }

        $stored = DB::transaction(function () use ($route, $data, $recorded, $config) {
            $route = CollectionRoute::query()->lockForUpdate()->findOrFail($route->id);
            $route->location_consent_at ??= now();
            $route->save();

            $current = RouteLivePosition::query()->where('collection_route_id', $route->id)->lockForUpdate()->first();
            if ($current && $recorded->lte($current->recorded_at)) {
                return null; // older than what we have: ignore
            }
            if ($current && $current->recorded_at->diffInSeconds($recorded) < $config['position_min_interval_seconds'] - 2) {
                return null; // too soon: the phone sends at most one every 20 s
            }
            $position = $current ?? new RouteLivePosition;
            $position->forceFill(['collection_route_id' => $route->id]);
            $position->fill([
                'latitude' => $data['latitude'],
                'longitude' => $data['longitude'],
                'accuracy_m' => $data['accuracy'] ?? null,
                'recorded_at' => $recorded->copy()->setTimezone(config('app.timezone')),
            ])->save();

            return $position;
        });

        if ($stored) {
            $this->noticeNear($route, (float) $data['latitude'], (float) $data['longitude']);
        }

        return ['stored' => $stored !== null, 'position' => $stored ?? $route->livePosition()->first()];
    }

    /** The collector stops sharing: the position row is deleted. Sharing can be turned on again. */
    public function stopSharing(CollectionRoute $route): void
    {
        DB::transaction(function () use ($route) {
            $route = CollectionRoute::query()->lockForUpdate()->findOrFail($route->id);
            $route->forceFill(['location_consent_at' => null])->save();
            $route->livePosition()->delete();
        });
    }

    /** @return array{latitude: float, longitude: float, accuracy: ?float, recorded_at: string, stale: bool}|null */
    public function livePosition(CollectionRoute $route): ?array
    {
        $p = $route->relationLoaded('livePosition') ? $route->livePosition : $route->livePosition()->first();
        if (! $p) {
            return null;
        }

        return [
            'latitude' => (float) $p->latitude,
            'longitude' => (float) $p->longitude,
            'accuracy' => $p->accuracy_m === null ? null : (float) $p->accuracy_m,
            'recorded_at' => $p->recorded_at->toIso8601String(),
            'stale' => $this->isStale($p),
        ];
    }

    // ------------------------------------------------------------ resident

    /**
     * What the resident may see about their own pickup on a route: a status, how many stops
     * come before theirs, an arrival window and when the location was last updated. Never the
     * collector's position, the route or other addresses.
     *
     * @return array<string, mixed>
     */
    public function tracking(CollectionRequest $request): array
    {
        $none = ['on_route' => false, 'status' => 'not_on_route', 'message' => 'Your pickup is not on a collection route yet.'];
        $stop = CollectionRouteStop::query()->where('collection_request_id', $request->id)
            ->whereHas('route', fn ($q) => $q->whereIn('status', [RouteStatus::Assigned->value, RouteStatus::InProgress->value, RouteStatus::Completed->value]))
            ->latest('id')->first();
        if (! $stop) {
            return $none;
        }
        $route = CollectionRoute::query()->with('livePosition')->find($stop->collection_route_id);
        $tz = config('ecocycle.collection.timezone');

        if ($stop->status === RouteStopStatus::Done) {
            return ['on_route' => true, 'status' => 'done', 'message' => 'Your waste was collected.', 'finished_at' => $stop->finished_at?->toIso8601String()];
        }
        if ($stop->status === RouteStopStatus::Skipped) {
            return ['on_route' => true, 'status' => 'skipped', 'message' => 'The collector could not collect your waste on this round. We will contact you.'];
        }
        if ($route->status === RouteStatus::Completed) {
            return $none;
        }
        if ($stop->status === RouteStopStatus::Arrived) {
            return ['on_route' => true, 'status' => 'arrived', 'message' => 'The collector has arrived.', 'stops_before' => 0];
        }

        $stops = $route->stops()->get();
        $before = $stops->filter(fn ($s) => $s->position < $stop->position && $s->status->isOpen())->values();
        $position = $route->livePosition;
        $fresh = $position && ! $this->isStale($position);

        if ($route->status === RouteStatus::Assigned) {
            [$from, $to] = $this->window($stop->planned_arrival_at, 15, 30);

            return ['on_route' => true, 'status' => 'planned', 'message' => 'Your pickup is planned on a route.', 'stops_before' => $before->count(),
                'eta_from' => $from, 'eta_to' => $to, 'last_update_at' => null, 'location_stale' => false, 'estimate' => true];
        }

        $eta = null;
        if ($fresh && $stop->hasLocation()) {
            $at = [(float) $position->latitude, (float) $position->longitude];
            $minutes = 0.0;
            foreach ($before->filter->hasLocation()->push($stop) as $s) {
                $minutes += $this->distance->travelMinutes($this->distance->distanceKm($at[0], $at[1], (float) $s->latitude, (float) $s->longitude));
                if ($s->id !== $stop->id) {
                    $minutes += $s->service_minutes;
                }
                $at = [(float) $s->latitude, (float) $s->longitude];
            }
            $eta = now()->addSeconds((int) round($minutes * 60));
            [$from, $to] = $this->window($eta, 5, 10);
        } else {
            $delay = $this->routes->progress($route->setRelation('stops', $stops))['delay_minutes'];
            [$from, $to] = $this->window($stop->planned_arrival_at?->copy()->addMinutes($delay), 10, 20);
        }

        return [
            'on_route' => true,
            'status' => 'on_the_way',
            'message' => $before->isEmpty() ? 'The collector is on the way to you.' : 'The collector is on the way.',
            'stops_before' => $before->count(),
            'eta_from' => $from,
            'eta_to' => $to,
            'last_update_at' => $position?->recorded_at?->toIso8601String(),
            'location_stale' => ! $fresh,
            'estimate' => true,
            'timezone' => $tz,
        ];
    }

    // -------------------------------------------------------------- helpers

    public function isStale(RouteLivePosition $position): bool
    {
        return $position->recorded_at->lt(now()->subMinutes((int) config('ecocycle.routes.position_stale_minutes')));
    }

    /**
     * STEP 16: a bin stop. on_my_way / arrived start the task; collected (photo, optional weight)
     * completes it (the bin is saved as emptied); skip fails it with the reason.
     *
     * @param  array<string, mixed>  $data
     */
    private function binStopAction(CollectionRouteStop $stop, User $user, string $action, array $data, ?UploadedFile $photo): void
    {
        $task = $stop->bin_task_id ? SmartBinCollectionTask::query()->find($stop->bin_task_id) : null;
        if (! $task || ! in_array($task->status, [BinTaskStatus::Planned, BinTaskStatus::InProgress], true)) {
            throw new ApiException('This bin stop has no planned task. Ask staff to plan it again.', 409);
        }
        match ($action) {
            'on_my_way', 'arrived' => $this->binTasks()->start($task, $user),
            'collected', 'partial' => $photo
                ? $this->binTasks()->complete($task, $user, ['collected_weight' => $data['actual_weight'] ?? $data['collected_weight'] ?? null, 'notes' => $data['notes'] ?? null], $photo)
                : throw ValidationException::withMessages(['photo' => 'Take a photo of the emptied bin.']),
            'skip' => blank($data['reason'] ?? null)
                ? throw ValidationException::withMessages(['reason' => 'Say why this bin was not emptied.'])
                : $this->binTasks()->fail($task, $user, $data['reason']),
            default => throw ValidationException::withMessages(['action' => 'Unknown action.']),
        };
    }

    private function binTasks(): BinTaskService
    {
        return app(BinTaskService::class);
    }

    /** Sets the next open stop's run "on the way" (the existing flow tells the resident once). */
    private function advance(CollectionRoute $route, User $user): void
    {
        $next = $route->stops()->get()->first(fn ($s) => $s->status === RouteStopStatus::Pending && $s->collection_id);
        $run = $next ? CollectionRun::query()->find($next->collection_id) : null;
        if (! $run || ! in_array($run->collection_status, [CollectionStatus::Assigned, CollectionStatus::Scheduled], true)) {
            return;
        }
        try {
            $this->assignments->collectorUpdate($run, $user, ['status' => CollectionStatus::EnRoute->value]);
        } catch (ValidationException $e) {
            // The stop button still works; the collector can press "On my way" themselves.
            Log::info('Route: next stop could not be set on the way.', ['route' => $route->id, 'stop' => $next->id, 'errors' => $e->errors()]);
        }
    }

    /** Tells the resident of the next pending stop, once, when about near_notice_minutes away. */
    private function noticeNear(CollectionRoute $route, float $lat, float $lng): void
    {
        $next = $route->stops()->get()->first(fn ($s) => $s->status === RouteStopStatus::Pending);
        if (! $next || ! $next->hasLocation() || $next->notified_near_at) {
            return;
        }
        $minutes = $this->distance->travelMinutes($this->distance->distanceKm($lat, $lng, (float) $next->latitude, (float) $next->longitude));
        if ($minutes > (int) config('ecocycle.routes.near_notice_minutes')) {
            return;
        }
        $claimed = CollectionRouteStop::query()->whereKey($next->id)->whereNull('notified_near_at')->update(['notified_near_at' => now(), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return; // another update got there first
        }
        $request = CollectionRequest::query()->find($next->collection_request_id);
        if ($request) {
            $this->requests->notifyResident($request, 'collector_nearby', 'Your collector is about 15 minutes away.',
                'the collector should reach you in about 15 minutes (an estimate). Please have your waste ready.', email: false, dedupeKey: "collector_nearby:{$next->id}");
        }
    }

    /**
     * An arrival window, rounded to 5 minutes, in the service timezone.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function window(?Carbon $at, int $before, int $after): array
    {
        if (! $at) {
            return [null, null];
        }
        $round = fn (Carbon $c) => $c->copy()->setTimezone(config('ecocycle.collection.timezone'))->setSecond(0)->minute((int) (floor($c->minute / 5) * 5));

        return [$round($at->copy()->subMinutes($before))->toIso8601String(), $round($at->copy()->addMinutes($after + 4))->toIso8601String()];
    }
}
