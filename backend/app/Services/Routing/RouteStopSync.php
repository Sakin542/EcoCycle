<?php

namespace App\Services\Routing;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\RouteStatus;
use App\Enums\RouteStopStatus;
use App\Models\Collection as CollectionRun;
use App\Models\CollectionRequest;
use App\Models\CollectionRoute;
use App\Models\CollectionRouteStop;
use App\Models\User;
use App\Services\WorkflowNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Keeps route stops in step with the pickups they point at (STEP 13). Called from the
 * Collection and CollectionRequest `updated` model events, so EVERY existing path (resident
 * cancel, staff cancel / reschedule / reassign, the collector's own progress) is covered
 * without changing those services:
 *
 *  - run arrived or collecting → stop arrived; collected / partly collected → stop done;
 *  - run missed → stop skipped (route in progress) or removed (route not started);
 *  - pickup cancelled or rejected, run cancelled, moved to another date or slot, or given to
 *    another collector → the stop is removed from the route and staff are told.
 *
 * Runs inside the caller's transaction; staff notices go out after it commits.
 */
class RouteStopSync
{
    private static int $paused = 0;

    public function __construct(
        private readonly RouteTimingService $timing,
        private readonly WorkflowNotifier $notifier,
    ) {}

    /** Runs $work without syncing: route services use it while they change runs themselves. */
    public static function paused(callable $work): mixed
    {
        self::$paused++;
        try {
            return $work();
        } finally {
            self::$paused--;
        }
    }

    public function runChanged(CollectionRun $run): void
    {
        if (self::$paused > 0) {
            return;
        }
        $stop = $this->activeStop((int) $run->collection_request_id);
        if (! $stop) {
            return;
        }
        $route = CollectionRoute::query()->lockForUpdate()->find($stop->collection_route_id);
        $status = $run->collection_status;

        if ($status->isActive() && $stop->collection_id !== $run->id) {
            $stop->forceFill(['collection_id' => $run->id]);
        }

        if ($run->wasChanged('collection_status')) {
            switch ($status) {
                case CollectionStatus::EnRoute:
                    // The resident was told by the existing "on the way" notice; remember it.
                    $stop->notified_on_way_at ??= now();
                    break;
                case CollectionStatus::Arrived:
                case CollectionStatus::Collecting:
                    if ($stop->status === RouteStopStatus::Pending) {
                        $stop->forceFill(['status' => RouteStopStatus::Arrived, 'arrived_at' => $run->arrived_at ?? now()]);
                    }
                    break;
                case CollectionStatus::Collected:
                case CollectionStatus::PartiallyCollected:
                    $stop->forceFill([
                        'status' => RouteStopStatus::Done,
                        'arrived_at' => $stop->arrived_at ?? $run->arrived_at,
                        'finished_at' => $run->completed_at ?? now(),
                    ]);
                    break;
                case CollectionStatus::Missed:
                    if ($route->status === RouteStatus::InProgress) {
                        $stop->forceFill(['status' => RouteStopStatus::Skipped, 'finished_at' => now(), 'skip_reason' => $run->failure_reason ?: 'Could not collect.']);
                    } else {
                        $this->remove($stop, $route, 'it was marked missed');

                        return;
                    }
                    break;
                case CollectionStatus::Cancelled:
                    if ($stop->status->isOpen()) {
                        $this->remove($stop, $route, 'its pickup run was cancelled or released');

                        return;
                    }
                    break;
                default:
                    break;
            }
        }

        if ($stop->status->isOpen()) {
            if ($run->wasChanged('collector_id') && $route->collector_id && $run->collector_id !== $route->collector_id) {
                $this->remove($stop, $route, 'it was given to another collector');

                return;
            }
            if ($run->wasChanged(['scheduled_date', 'pickup_time_slot_id']) && ! $this->fits($route, $run->scheduled_date, $run->pickup_time_slot_id)) {
                $this->remove($stop, $route, 'it was rescheduled to another date or slot');

                return;
            }
        }

        if ($stop->isDirty()) {
            $stop->save();
        }
    }

    public function requestChanged(CollectionRequest $request): void
    {
        if (self::$paused > 0) {
            return;
        }
        $stop = $this->activeStop($request->id);
        if (! $stop || ! $stop->status->isOpen()) {
            return;
        }
        $route = CollectionRoute::query()->lockForUpdate()->find($stop->collection_route_id);

        if ($request->wasChanged('status') && in_array($request->status, [CollectionRequestStatus::Cancelled, CollectionRequestStatus::Rejected], true)) {
            $this->remove($stop, $route, "the pickup was {$request->status->label()}");
        } elseif ($request->wasChanged('status') && $request->status === CollectionRequestStatus::Missed && $route->status !== RouteStatus::InProgress) {
            $this->remove($stop, $route, 'it was marked missed');
        } elseif ($request->wasChanged(['requested_date', 'pickup_time_slot_id']) && ! $this->fits($route, $request->requested_date, $request->pickup_time_slot_id)) {
            $this->remove($stop, $route, 'it was rescheduled to another date or slot');
        }
    }

    /** The pickup's date and slot still match the route (a route without a slot takes the whole day). */
    public function fits(CollectionRoute $route, ?Carbon $date, ?int $slotId): bool
    {
        return $date && $date->toDateString() === $route->service_date->toDateString()
            && ($route->pickup_time_slot_id === null || $route->pickup_time_slot_id === $slotId);
    }

    private function activeStop(int $requestId): ?CollectionRouteStop
    {
        return CollectionRouteStop::query()->where('active_request_id', $requestId)->lockForUpdate()->first();
    }

    /** Takes the stop off the route, closes the gap, re-times the route and tells staff after commit. */
    private function remove(CollectionRouteStop $stop, CollectionRoute $route, string $why): void
    {
        $code = CollectionRequest::withTrashed()->whereKey($stop->collection_request_id)->value('request_code');
        $stop->delete();

        $route->stops()->get()->values()->each(function (CollectionRouteStop $s, int $i) {
            if ($s->position !== $i + 1) {
                $s->forceFill(['position' => $i + 1])->save();
            }
        });
        if ($route->status->isEditable()) {
            $this->timing->apply($route);
        }

        $recipients = User::query()->whereIn('id', array_filter([$route->created_by, $route->assigned_by]))->get();
        DB::afterCommit(function () use ($recipients, $route, $code, $why) {
            foreach ($recipients as $user) {
                $this->notifier->send($user, $route, 'route_stop_removed', 'Pickup removed from a route.',
                    "{$code} was taken off route {$route->route_code} because {$why}.", "/admin/collection-routes/{$route->id}",
                    email: false, dedupeKey: "route_stop_removed:{$code}");
            }
        });
    }
}
