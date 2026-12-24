<?php

namespace App\Services\SmartBins\Alerts;

use App\Enums\BinAlertType;
use App\Enums\BinTaskPriority;
use App\Enums\BinTaskStatus;
use App\Enums\RouteStatus;
use App\Enums\RouteStopStatus;
use App\Enums\RouteStopType;
use App\Exceptions\ApiException;
use App\Models\CollectionRoute;
use App\Models\CollectionRouteStop;
use App\Models\Collector;
use App\Models\PickupTimeSlot;
use App\Models\SmartBin;
use App\Models\SmartBinAlert;
use App\Models\SmartBinCollectionTask;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\CollectionAssignmentService;
use App\Services\Routing\RouteTimingService;
use App\Services\SmartBins\BinFileStorage;
use App\Services\SmartBins\SmartBinReadingService;
use App\Services\VehicleAvailabilityService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Bin collection tasks (STEP 16): emptying a bin. A task is NOT a collection_request (those
 * belong to residents and use their slot places); it never creates a resident or an address.
 *
 * - A full alert creates a task due in 24 h (high), an overflow one due in 6 h (urgent)
 *   (config bin_alerts.tasks). Full turning into overflow raises the existing task.
 * - Mode (config): "approve" = staff approve each automatic task; "automatic" = ready to plan.
 * - One active task per bin: UNIQUE active_bin_id.
 * - Staff assign a task to a collector (and vehicle) or add it to a route as a "bin" stop. The
 *   collector limits, vehicle availability (VehicleAvailabilityService) and capacity
 *   (pickups + bins, CollectionAssignmentService) are checked. The load is an estimate:
 *   capacity litres × level × kg per litre of the waste category.
 * - Emptied before the task starts: cancelled with the reason. Completed: the bin is saved as
 *   emptied through SmartBinReadingService (which closes the overflow and the alerts). Failed:
 *   a reason; the alert stays open and staff plan it again.
 */
class BinTaskService
{
    public function __construct(
        private readonly SmartBinReadingService $readings,
        private readonly CollectionAssignmentService $assignments,
        private readonly VehicleAvailabilityService $vehicles,
        private readonly RouteTimingService $timing,
        private readonly BinFileStorage $files,
        private readonly BinAlertNotifier $notifier,
    ) {}

    public static function mode(): string
    {
        return config('ecocycle.bin_alerts.tasks.mode') === 'automatic' ? 'automatic' : 'approve';
    }

    // ---------------------------------------------------------------- automatic

    /** A full or overflow alert opened: create the task, or raise the one that exists. */
    public function alertOpened(SmartBinAlert $alert): ?SmartBinCollectionTask
    {
        if (! in_array($alert->type, [BinAlertType::Full, BinAlertType::Overflow], true)) {
            return null;
        }
        $rule = config('ecocycle.bin_alerts.tasks.'.$alert->type->value);
        $priority = BinTaskPriority::from($rule['priority']);
        $due = now()->addHours((int) $rule['due_hours']);

        try {
            return DB::transaction(function () use ($alert, $priority, $due) {
                $bin = SmartBin::query()->with('category')->lockForUpdate()->find($alert->smart_bin_id);
                if (! $bin || ! $bin->inService()) {
                    return null;
                }
                $task = SmartBinCollectionTask::query()->where('active_bin_id', $bin->id)->lockForUpdate()->first();
                if ($task) {
                    if ($priority->rank() > $task->priority->rank()) {
                        $task->forceFill([
                            'priority' => $priority,
                            'due_at' => $task->due_at->lt($due) ? $task->due_at : $due,
                            'alert_id' => $alert->id,
                            'notes' => trim(($task->notes ? $task->notes."\n" : '')."Raised to {$priority->label()}: {$alert->type->label()}."),
                        ])->save();
                    }

                    return $task;
                }

                return $this->newTask($bin, $alert, "Automatic: {$alert->title}", $priority, $due, true, null);
            });
        } catch (UniqueConstraintViolationException) {
            return SmartBinCollectionTask::query()->where('active_bin_id', $alert->smart_bin_id)->first();
        }
    }

    /** The bin was emptied (STEP 14 "emptied" reading): tasks not started yet are cancelled. */
    public function binEmptied(SmartBin $bin): void
    {
        $task = SmartBinCollectionTask::query()->where('active_bin_id', $bin->id)->lockForUpdate()->first();
        if ($task && $task->status->notStarted()) {
            $this->closeTask($task, BinTaskStatus::Cancelled, ['cancelled_at' => now(), 'cancellation_reason' => 'The bin was emptied before the task started.'], 'Bin emptied before the visit.');
        }
    }

    // ---------------------------------------------------------------- staff

    /** @param array{reason: string, priority?: string, due_at?: ?string, notes?: ?string} $data */
    public function create(SmartBin $bin, User $by, array $data): SmartBinCollectionTask
    {
        try {
            return DB::transaction(function () use ($bin, $by, $data) {
                $bin = SmartBin::query()->with('category')->lockForUpdate()->findOrFail($bin->id);
                if (! $bin->inService()) {
                    throw ValidationException::withMessages(['smart_bin_id' => 'Only bins in use (active or full) can get a collection task.']);
                }
                if (SmartBinCollectionTask::query()->where('active_bin_id', $bin->id)->exists()) {
                    throw new ApiException('This bin already has an active collection task.', 409);
                }
                $priority = BinTaskPriority::from($data['priority'] ?? 'normal');
                $due = ! empty($data['due_at']) ? Carbon::parse($data['due_at'], config('ecocycle.collection.timezone')) : now()->addDay();
                $alert = SmartBinAlert::query()->where('smart_bin_id', $bin->id)->unresolved()->whereIn('type', ['overflow', 'full'])->orderByDesc('id')->first();

                return $this->newTask($bin, $alert, $data['reason'], $priority, $due, false, $by, $data['notes'] ?? null);
            });
        } catch (UniqueConstraintViolationException) {
            throw new ApiException('This bin already has an active collection task.', 409);
        }
    }

    public function approve(SmartBinCollectionTask $task, User $by): SmartBinCollectionTask
    {
        return DB::transaction(function () use ($task, $by) {
            $task = $this->lock($task);
            if ($task->status !== BinTaskStatus::Pending) {
                throw new ApiException("This task is {$task->status->label()}.", 409);
            }
            $task->forceFill(['status' => BinTaskStatus::Approved, 'approved_by' => $by->id, 'approved_at' => now()])->save();

            return $task;
        });
    }

    /**
     * Gives the task to a collector (and vehicle) on a date (and slot). Checks the collector's
     * limits, the vehicle's availability and its load (pickups and bins together).
     *
     * @param  array{collector_id: int, vehicle_id?: ?int, planned_date: string, pickup_time_slot_id?: ?int}  $data
     */
    public function assign(SmartBinCollectionTask $task, User $by, array $data): SmartBinCollectionTask
    {
        $task = DB::transaction(function () use ($task, $data) {
            $task = $this->lock($task);
            $this->ensurePlannable($task);
            if ($task->route_stop_id) {
                throw new ApiException('This task is on a route. Remove it from the route first, or assign the route.', 409);
            }
            $collector = Collector::query()->with('user.roles.permissions')->lockForUpdate()->findOrFail($data['collector_id']);
            $date = Carbon::parse($data['planned_date'], config('ecocycle.collection.timezone'))->startOfDay();
            $slot = ! empty($data['pickup_time_slot_id']) ? PickupTimeSlot::query()->find($data['pickup_time_slot_id']) : null;
            $vehicle = ! empty($data['vehicle_id']) ? Vehicle::withTrashed()->lockForUpdate()->findOrFail($data['vehicle_id']) : null;
            $this->check($task, $collector, $vehicle, $date, $slot);

            $task->forceFill([
                'status' => BinTaskStatus::Planned,
                'collector_id' => $collector->id,
                'vehicle_id' => $vehicle?->id,
                'planned_date' => $date->toDateString(),
                'pickup_time_slot_id' => $slot?->id,
                'estimated_load_kg' => $this->estimateKg($task->smartBin()->with('category')->first()),
                'failure_reason' => $task->status === BinTaskStatus::Failed ? $task->failure_reason : null,
            ])->save();

            return $task;
        });
        DB::afterCommit(fn () => $this->notifier->taskAssigned($task));

        return $task;
    }

    /** Adds the task to a draft or assigned route as a "bin" stop (checked like the route's pickups). */
    public function addToRoute(SmartBinCollectionTask $task, CollectionRoute $route, User $by): SmartBinCollectionTask
    {
        try {
            $task = DB::transaction(function () use ($task, $route) {
                $route = CollectionRoute::query()->lockForUpdate()->findOrFail($route->id);
                $task = $this->lock($task);
                $this->ensurePlannable($task);
                if ($task->route_stop_id) {
                    throw new ApiException('This task is already on a route.', 409);
                }
                if (! $route->status->isEditable()) {
                    throw new ApiException("A route that is {$route->status->label()} can't take new stops.", 409);
                }
                $max = (int) config('ecocycle.routes.max_stops');
                if ($route->stops()->count() >= $max) {
                    throw ValidationException::withMessages(['route_id' => "A route can have at most {$max} stops."]);
                }
                $bin = SmartBin::query()->with('category')->findOrFail($task->smart_bin_id);
                $task->forceFill(['estimated_load_kg' => $this->estimateKg($bin)]);

                if ($route->status === RouteStatus::Assigned) {
                    $this->check($task, Collector::query()->with('user.roles.permissions')->findOrFail($route->collector_id),
                        $route->vehicle_id ? Vehicle::withTrashed()->find($route->vehicle_id) : null, $route->service_date, $route->timeSlot);
                }
                $stop = new CollectionRouteStop(['position' => $route->stops()->max('position') + 1, 'service_minutes' => (int) config('ecocycle.bin_alerts.tasks.service_minutes')]);
                $stop->forceFill([
                    'collection_route_id' => $route->id, 'stop_type' => RouteStopType::Bin, 'smart_bin_id' => $bin->id,
                    'bin_task_id' => $task->id, 'active_bin_task_id' => $task->id,
                    'latitude' => $bin->latitude, 'longitude' => $bin->longitude, 'status' => RouteStopStatus::Pending,
                ])->save();
                $task->forceFill([
                    'status' => BinTaskStatus::Planned, 'route_stop_id' => $stop->id, 'planned_date' => $route->service_date->toDateString(),
                    'pickup_time_slot_id' => $route->pickup_time_slot_id, 'collector_id' => $route->collector_id, 'vehicle_id' => $route->vehicle_id,
                ])->save();
                $this->timing->apply($route);

                return $task;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ApiException('This task was just added to another route. Refresh and try again.', 409);
        }
        if ($task->collector_id) {
            DB::afterCommit(fn () => $this->notifier->taskAssigned($task));
        }

        return $task;
    }

    /**
     * The route is being assigned (CollectionRouteService): every bin stop is checked for the
     * route's collector and vehicle and planned with them. Returns an error per failing stop.
     *
     * @return array<string, string>
     */
    public function planRouteStops(CollectionRoute $route): array
    {
        $errors = [];
        $collector = Collector::query()->with('user.roles.permissions')->find($route->collector_id);
        $vehicle = $route->vehicle_id ? Vehicle::withTrashed()->find($route->vehicle_id) : null;
        foreach ($route->stops()->where('stop_type', RouteStopType::Bin->value)->get() as $stop) {
            $task = $stop->bin_task_id ? SmartBinCollectionTask::query()->lockForUpdate()->find($stop->bin_task_id) : null;
            if (! $task || ! $task->status->isActive()) {
                continue;
            }
            $task->forceFill(['estimated_load_kg' => $this->estimateKg(SmartBin::withTrashed()->with('category')->find($task->smart_bin_id))]);
            try {
                $this->check($task, $collector, $vehicle, $route->service_date, $route->timeSlot);
            } catch (ValidationException $e) {
                $errors["stops.{$stop->id}"] = "{$task->task_code}: ".collect($e->errors())->flatten()->first();

                continue;
            }
            $task->forceFill(['status' => BinTaskStatus::Planned, 'collector_id' => $collector?->id, 'vehicle_id' => $vehicle?->id,
                'planned_date' => $route->service_date->toDateString(), 'pickup_time_slot_id' => $route->pickup_time_slot_id])->save();
        }

        return $errors;
    }

    /** A bin stop left a route (removed, or the route was cancelled): the task can be planned again. */
    public function releaseStop(CollectionRouteStop $stop): void
    {
        $task = $stop->bin_task_id ? SmartBinCollectionTask::query()->lockForUpdate()->find($stop->bin_task_id) : null;
        if ($task && $task->status->notStarted() && $task->route_stop_id === $stop->id) {
            $task->forceFill(['status' => BinTaskStatus::Approved, 'route_stop_id' => null, 'collector_id' => null, 'vehicle_id' => null,
                'planned_date' => null, 'pickup_time_slot_id' => null])->save();
        }
        if ($stop->exists && $stop->active_bin_task_id) {
            $stop->forceFill(['active_bin_task_id' => null])->save();
        }
    }

    public function cancel(SmartBinCollectionTask $task, User $by, string $reason): SmartBinCollectionTask
    {
        return DB::transaction(function () use ($task, $reason) {
            $task = $this->lock($task);
            if (! $task->status->notStarted()) {
                throw new ApiException("A task that is {$task->status->label()} can't be cancelled.", 409);
            }

            return $this->closeTask($task, BinTaskStatus::Cancelled, ['cancelled_at' => now(), 'cancellation_reason' => $reason], $reason);
        });
    }

    // ---------------------------------------------------------------- collector

    public function start(SmartBinCollectionTask $task, User $user): SmartBinCollectionTask
    {
        return DB::transaction(function () use ($task) {
            $task = $this->lock($task);
            if (! in_array($task->status, [BinTaskStatus::Planned, BinTaskStatus::InProgress], true)) {
                throw new ApiException("This task is {$task->status->label()}.", 409);
            }
            if ($task->status === BinTaskStatus::Planned) {
                $task->forceFill(['status' => BinTaskStatus::InProgress, 'started_at' => now()])->save();
            }
            $this->stopStatus($task, RouteStopStatus::Arrived);

            return $task;
        });
    }

    /**
     * Done: saved as emptied through SmartBinReadingService (closes the overflow and the alerts,
     * resolves residents' full reports). A photo is the proof; the weight is optional.
     *
     * @param  array{collected_weight?: ?float, notes?: ?string}  $data
     */
    public function complete(SmartBinCollectionTask $task, User $user, array $data, UploadedFile $photo): SmartBinCollectionTask
    {
        $path = $this->files->store($photo, "smart-bins/{$task->smart_bin_id}/tasks");
        try {
            return DB::transaction(function () use ($task, $user, $data, $path) {
                $task = $this->lock($task);
                if (! in_array($task->status, [BinTaskStatus::Planned, BinTaskStatus::InProgress], true)) {
                    throw new ApiException("This task is {$task->status->label()}.", 409);
                }
                $bin = SmartBin::query()->findOrFail($task->smart_bin_id);
                $task->forceFill([
                    'status' => BinTaskStatus::Completed, 'active_bin_id' => null, 'started_at' => $task->started_at ?? now(), 'completed_at' => now(),
                    'collected_weight' => isset($data['collected_weight']) ? (float) $data['collected_weight'] : null,
                    'proof_photo_path' => $path, 'notes' => trim(($task->notes ? $task->notes."\n" : '').($data['notes'] ?? '')) ?: null,
                ])->save();
                $reading = $this->readings->markEmptied($bin, $user, "Bin task {$task->task_code}")['reading'];
                $task->forceFill(['reading_id' => $reading->id])->save();
                $this->stopStatus($task, RouteStopStatus::Done);

                return $task;
            });
        } catch (\Throwable $e) {
            $this->files->delete($path);
            throw $e;
        }
    }

    /** Not done: the reason is kept, the alert stays open, staff plan it again. */
    public function fail(SmartBinCollectionTask $task, User $user, string $reason): SmartBinCollectionTask
    {
        return DB::transaction(function () use ($task, $reason) {
            $task = $this->lock($task);
            if (! in_array($task->status, [BinTaskStatus::Planned, BinTaskStatus::InProgress], true)) {
                throw new ApiException("This task is {$task->status->label()}.", 409);
            }
            $task->forceFill(['status' => BinTaskStatus::Failed, 'failure_reason' => $reason, 'failed_at' => now()])->save();
            $this->stopStatus($task, RouteStopStatus::Skipped, $reason);
            if ($task->route_stop_id) {
                CollectionRouteStop::query()->whereKey($task->route_stop_id)->update(['active_bin_task_id' => null, 'updated_at' => now()]);
                $task->forceFill(['route_stop_id' => null])->save();
            }

            return $task;
        });
    }

    public function photoUrl(SmartBinCollectionTask $task): ?string
    {
        return $this->files->link($task->proof_photo_path);
    }

    /** Estimated kg in a bin now: capacity litres × real level × kg per litre of its category. */
    public function estimateKg(?SmartBin $bin): float
    {
        if (! $bin) {
            return 0.0;
        }
        $perLitre = config('ecocycle.bin_alerts.tasks.kg_per_litre');
        $factor = (float) ($perLitre[$bin->category?->slug ?? ''] ?? $perLitre['default']);
        $level = $bin->last_reading_at ? (int) $bin->current_fill_percentage : 100;

        return round((float) $bin->capacity * $level / 100 * $factor, 2);
    }

    // ---------------------------------------------------------------- helpers

    private function newTask(SmartBin $bin, ?SmartBinAlert $alert, string $reason, BinTaskPriority $priority, Carbon $due, bool $automatic, ?User $by, ?string $notes = null): SmartBinCollectionTask
    {
        $task = new SmartBinCollectionTask(['reason' => mb_substr($reason, 0, 255), 'notes' => $notes]);
        $task->forceFill([
            'task_code' => $this->code(),
            'smart_bin_id' => $bin->id,
            'alert_id' => $alert?->id,
            'active_bin_id' => $bin->id,
            'priority' => $priority,
            'status' => $automatic && self::mode() === 'approve' ? BinTaskStatus::Pending : BinTaskStatus::Approved,
            'created_automatically' => $automatic,
            'due_at' => $due,
            'level_before' => $bin->last_reading_at ? $bin->current_fill_percentage : null,
            'estimated_load_kg' => $this->estimateKg($bin),
            'created_by' => $by?->id,
            'approved_by' => ! $automatic ? $by?->id : null,
            'approved_at' => ! $automatic || self::mode() === 'automatic' ? now() : null,
        ])->save();

        return $task;
    }

    /** Collector limits, vehicle availability and capacity (pickups and bins together). */
    private function check(SmartBinCollectionTask $task, ?Collector $collector, ?Vehicle $vehicle, Carbon $date, ?PickupTimeSlot $slot): void
    {
        if (! $collector) {
            throw ValidationException::withMessages(['collector_id' => 'Choose the collector.']);
        }
        if ($reason = $this->assignments->collectorLimitReason($collector, $date, $slot?->id, $task->id)) {
            throw ValidationException::withMessages(['collector_id' => $reason]);
        }
        if (! $vehicle) {
            return;
        }
        if ($reason = $this->vehicles->reason($vehicle, $date, $slot, ['collector_id' => $collector->id, 'collector_user_id' => $collector->user_id])) {
            throw ValidationException::withMessages(['vehicle_id' => $reason]);
        }
        $load = $this->assignments->vehicleLoadKg($vehicle->id, $date, $slot?->id, $task->id) + (float) $task->estimated_load_kg;
        if ($load > (float) $vehicle->capacity) {
            throw ValidationException::withMessages(['vehicle_id' => "{$vehicle->vehicle_code} can carry ".(float) $vehicle->capacity.' kg; with this bin it would need about '.round($load).' kg (an estimate).']);
        }
    }

    private function ensurePlannable(SmartBinCollectionTask $task): void
    {
        if ($task->status === BinTaskStatus::Pending) {
            throw new ApiException('Approve the task first.', 409);
        }
        if (! in_array($task->status, [BinTaskStatus::Approved, BinTaskStatus::Planned, BinTaskStatus::Failed], true)) {
            throw new ApiException("A task that is {$task->status->label()} can't be planned.", 409);
        }
    }

    /** @param array<string, mixed> $fields */
    private function closeTask(SmartBinCollectionTask $task, BinTaskStatus $status, array $fields, string $stopReason): SmartBinCollectionTask
    {
        $task->forceFill(['status' => $status, 'active_bin_id' => null] + $fields)->save();
        if ($task->route_stop_id && ($stop = CollectionRouteStop::query()->with('route')->find($task->route_stop_id))) {
            if ($stop->route && $stop->route->status->isEditable() && $stop->status === RouteStopStatus::Pending) {
                $stop->delete();
                $this->renumber($stop->route);
                $this->timing->apply($stop->route);
            } elseif ($stop->status->isOpen()) {
                $stop->forceFill(['status' => RouteStopStatus::Skipped, 'finished_at' => now(), 'skip_reason' => $stopReason, 'active_bin_task_id' => null])->save();
            }
        }

        return $task;
    }

    private function stopStatus(SmartBinCollectionTask $task, RouteStopStatus $status, ?string $reason = null): void
    {
        if (! $task->route_stop_id || ! ($stop = CollectionRouteStop::query()->find($task->route_stop_id))) {
            return;
        }
        $fields = ['status' => $status];
        if ($status === RouteStopStatus::Arrived) {
            $fields['arrived_at'] = $stop->arrived_at ?? now();
        } else {
            $fields += ['finished_at' => now(), 'skip_reason' => $reason, 'arrived_at' => $stop->arrived_at ?? ($status === RouteStopStatus::Done ? now() : null)];
        }
        $stop->forceFill($fields)->save();
    }

    private function renumber(CollectionRoute $route): void
    {
        $route->stops()->orderBy('position')->get()->values()->each(function (CollectionRouteStop $s, int $i) {
            if ($s->position !== $i + 1) {
                $s->forceFill(['position' => $i + 1])->save();
            }
        });
    }

    private function lock(SmartBinCollectionTask $task): SmartBinCollectionTask
    {
        return SmartBinCollectionTask::query()->lockForUpdate()->findOrFail($task->id);
    }

    private function code(): string
    {
        do {
            $code = 'BT-'.now(config('ecocycle.collection.timezone'))->format('Ymd').'-'.Str::upper(Str::random(4));
        } while (SmartBinCollectionTask::query()->where('task_code', $code)->exists());

        return $code;
    }
}
