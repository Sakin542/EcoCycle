<?php

namespace App\Services;

use App\Enums\CollectionAssignmentStatus;
use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\CollectorAvailability;
use App\Enums\TrackingStatus;
use App\Enums\VehicleStatus;
use App\Enums\VerificationStatus;
use App\Models\Collection as CollectionRun;
use App\Models\CollectionRequest;
use App\Models\Collector;
use App\Models\User;
use App\Models\Vehicle;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Collector and vehicle assignment for pickups, and the collector's progress updates (STEP 10).
 *
 * A Collection (run) is created when a collector is first assigned. Reassignment updates
 * the run and closes the previous collection_assignments row, so history is exact.
 * Conflicts are checked on locked collector / vehicle rows inside the transaction:
 *  - the collector must be verified, available or on duty, and an active user;
 *  - at most `collector_max_per_slot` runs per slot and `collector_max_per_day` per day;
 *  - a vehicle must be usable, of a type that suits the request, not out with another
 *    collector in the same slot, and not loaded beyond its capacity for that slot.
 */
class CollectionAssignmentService
{
    public const PROOF_DIR = 'collection-proof';

    public function __construct(
        private readonly CollectionRequestService $requests,
        private readonly WorkflowNotifier $notifier,
    ) {}

    // ---------------------------------------------------------------- queries

    /**
     * Collectors who can take work, with their load on a date and slot.
     *
     * @return Collection<int, array{collector: Collector, day_load: int, slot_load: int, available: bool}>
     */
    public function collectorOptions(?Carbon $date = null, ?int $slotId = null): Collection
    {
        $config = config('ecocycle.collection');

        return Collector::query()
            ->with(['user', 'vehicles' => fn ($q) => $q->wherePivotNull('released_at')])
            ->where('verification_status', VerificationStatus::Verified->value)
            ->whereIn('availability_status', [CollectorAvailability::Available->value, CollectorAvailability::OnDuty->value])
            ->whereHas('user', fn ($u) => $u->where('status', 'active'))
            ->get()
            ->map(function (Collector $c) use ($date, $slotId, $config) {
                $day = $date ? $this->load($c->id, null, $date) : 0;
                $slot = $date && $slotId ? $this->load($c->id, null, $date, $slotId) : 0;

                return [
                    'collector' => $c,
                    'day_load' => $day,
                    'slot_load' => $slot,
                    'available' => $day < $config['collector_max_per_day'] && $slot < $config['collector_max_per_slot'],
                ];
            })
            ->sortBy([['available', 'desc'], ['day_load', 'asc']])
            ->values();
    }

    /** @return Collection<int, Vehicle> */
    public function vehicleOptions(): Collection
    {
        return Vehicle::query()->whereIn('current_status', [VehicleStatus::Available->value, VehicleStatus::InService->value])->orderBy('vehicle_code')->get();
    }

    /** The signed-in collector's runs. @param array<string, mixed> $filters */
    public function paginateForCollector(Collector $collector, array $filters): LengthAwarePaginator
    {
        $today = Carbon::now(config('ecocycle.collection.timezone'))->toDateString();

        return CollectionRun::query()
            ->where('collector_id', $collector->id)
            ->with(['collectionRequest' => fn ($q) => $q->with(['category', 'item', 'address', 'timeSlot', 'user']), 'vehicle', 'timeSlot'])
            ->when(($filters['scope'] ?? 'upcoming') === 'today', fn ($q) => $q->whereDate('scheduled_date', $today))
            ->when(($filters['scope'] ?? 'upcoming') === 'upcoming', fn ($q) => $q->whereDate('scheduled_date', '>=', $today)->whereIn('collection_status', CollectionStatus::activeValues()))
            ->when(($filters['scope'] ?? null) === 'past', fn ($q) => $q->where(fn ($w) => $w->whereDate('scheduled_date', '<', $today)->orWhereNotIn('collection_status', CollectionStatus::activeValues())))
            ->orderBy('scheduled_date')
            ->orderBy('pickup_time_slot_id')
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 30));
    }

    // ---------------------------------------------------------------- staff

    /**
     * Assigns (or reassigns) a collector, and optionally a vehicle, to a scheduled request.
     * An approved request with a date and slot is scheduled on the way.
     */
    public function assign(CollectionRequest $request, User $actor, int $collectorId, ?int $vehicleId = null, ?string $notes = null): CollectionRequest
    {
        $notices = [];

        DB::transaction(function () use ($request, $actor, $collectorId, $vehicleId, $notes, &$notices) {
            $request = CollectionRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! in_array($request->status, [CollectionRequestStatus::Approved, CollectionRequestStatus::Scheduled, CollectionRequestStatus::Assigned], true)) {
                throw ValidationException::withMessages(['collector_id' => "A {$request->status->label()} request can't be assigned. Approve and schedule it first."]);
            }

            $run = $request->collections()->whereIn('collection_status', CollectionStatus::activeValues())->lockForUpdate()->latest('id')->first();
            if ($run && in_array($run->collection_status, [CollectionStatus::EnRoute, CollectionStatus::Arrived, CollectionStatus::Collecting], true)) {
                throw ValidationException::withMessages(['collector_id' => 'The collector is already on the way. Reassign after this run ends.']);
            }

            $date = Carbon::parse($request->requested_date->toDateString());
            $collector = $this->checkCollector($collectorId, $date, (int) $request->pickup_time_slot_id, $run?->id);
            $vehicleId ??= $run?->vehicle_id;
            $vehicle = $vehicleId ? $this->checkVehicle($vehicleId, $request, $collector, $date, $run?->id) : null;
            if (! $vehicle && $request->request_type->requiresVehicle()) {
                throw ValidationException::withMessages(['vehicle_id' => "{$request->request_type->label()} needs a vehicle. Choose one that can carry it."]);
            }
            if ($run && $run->collector_id === $collector->id && $run->vehicle_id === $vehicle?->id) {
                throw ValidationException::withMessages(['collector_id' => "This pickup is already assigned to {$collector->user->name}."]);
            }

            if ($request->status === CollectionRequestStatus::Approved) {
                $request->forceFill(['scheduled_at' => now()]);
                $this->requests->transition($request, $actor, CollectionRequestStatus::Scheduled, 'Scheduled while assigning a collector.');
            }

            $previous = null;
            if ($run) {
                $previous = $run->collector_id !== $collector->id ? $run->collector()->with('user')->first() : null;
                $run->assignments()->where('assignment_status', CollectionAssignmentStatus::Active->value)
                    ->update(['assignment_status' => CollectionAssignmentStatus::Reassigned->value, 'unassigned_at' => now(), 'updated_at' => now()]);
                $run->forceFill(['collector_id' => $collector->id, 'vehicle_id' => $vehicle?->id, 'assigned_by' => $actor->id, 'assigned_at' => now()])->save();
            } else {
                $run = new CollectionRun([
                    'scheduled_date' => $date->toDateString(),
                    'pickup_time_slot_id' => $request->pickup_time_slot_id,
                ]);
                $run->forceFill([
                    'collection_request_id' => $request->id,
                    'collector_id' => $collector->id,
                    'vehicle_id' => $vehicle?->id,
                    'collection_status' => CollectionStatus::Assigned,
                    'assigned_by' => $actor->id,
                    'assigned_at' => now(),
                ])->save();
                $run->trackingEvents()->create(['status' => TrackingStatus::Assigned, 'recorded_at' => now()]);
            }

            $run->assignments()->create([
                'collector_id' => $collector->id,
                'vehicle_id' => $vehicle?->id,
                'assigned_by' => $actor->id,
                'assigned_at' => now(),
                'assignment_status' => CollectionAssignmentStatus::Active,
                'notes' => $notes,
            ]);

            $label = trim("{$collector->user->name}".($vehicle ? " with {$vehicle->vehicle_code}" : '').($notes ? ". {$notes}" : ''));
            if ($request->status === CollectionRequestStatus::Assigned) {
                $this->requests->record($request, $actor, 'assignment', $request->status, $request->status, "Reassigned to {$label}.", $run->id);
            } else {
                $this->requests->transition($request, $actor, CollectionRequestStatus::Assigned, "Assigned to {$label}.", $run->id);
            }

            $notices[] = fn () => $this->notifyCollector($collector, $request, $previous ? 'collection_reassigned_to_you' : 'collection_assigned', 'New pickup assigned to you.',
                "you have a pickup on {$this->when($request)}. Open it for the address and instructions.");
            if ($previous) {
                $notices[] = fn () => $this->notifyCollector($previous, $request, 'collection_reassigned', 'Pickup reassigned.',
                    "the pickup {$request->request_code} was given to another collector. You no longer need to attend.");
            } else {
                $notices[] = fn () => $this->requests->notifyResident($request, 'collector_assigned', 'Collector assigned.',
                    "{$collector->user->name} will collect your waste on {$this->when($request)}.");
            }
        });

        foreach ($notices as $notice) {
            $notice();
        }

        return $request->refresh();
    }

    /**
     * After a reschedule: the run follows the request if the collector (and vehicle) are
     * free at the new time; otherwise the assignment is released. Returns the collector notice.
     */
    public function followReschedule(CollectionRun $run, CollectionRequest $request, User $actor): ?Closure
    {
        $collector = $run->collector()->with('user')->first();
        $date = Carbon::parse($request->requested_date->toDateString());

        try {
            $this->checkCollector($collector->id, $date, (int) $request->pickup_time_slot_id, $run->id);
            if ($run->vehicle_id) {
                $this->checkVehicle($run->vehicle_id, $request, $collector, $date, $run->id);
            }
            $run->forceFill(['scheduled_date' => $date->toDateString(), 'pickup_time_slot_id' => $request->pickup_time_slot_id])->save();

            return fn () => $this->notifyCollector($collector, $request, 'collection_schedule_changed', 'Pickup time changed.',
                "the pickup {$request->request_code} moved to {$this->when($request)}.", dedupeKey: "collection_schedule_changed:{$request->requested_date->toDateString()}:{$request->pickup_time_slot_id}");
        } catch (ValidationException) {
            $this->endRun($run, CollectionStatus::Cancelled, CollectionAssignmentStatus::Released, 'Released after rescheduling: collector not free at the new time.');
            if ($request->status === CollectionRequestStatus::Assigned) {
                $this->requests->transition($request, $actor, CollectionRequestStatus::Scheduled, 'Collector released after rescheduling; assign a new one.', $run->id);
            }

            return fn () => $this->notifyCollector($collector, $request, 'collection_cancelled', 'Pickup removed from your list.',
                "the pickup {$request->request_code} was rescheduled to a time you are not free. You no longer need to attend.");
        }
    }

    /**
     * Ends the live run of a request (cancelled, missed, collected…). Runs inside the caller's
     * transaction; returns the collector notice to send after commit.
     */
    public function closeActiveRun(CollectionRequest $request, ?User $actor, CollectionStatus $status, ?string $notes): ?Closure
    {
        $run = $request->collections()->whereIn('collection_status', CollectionStatus::activeValues())->lockForUpdate()->latest('id')->first();
        if (! $run) {
            return null;
        }

        $done = in_array($status, [CollectionStatus::Collected, CollectionStatus::PartiallyCollected], true);
        $this->endRun($run, $status, $done ? CollectionAssignmentStatus::Completed : CollectionAssignmentStatus::Released, $notes);
        $this->requests->record($request, $actor, 'status', null, $status, "Run #{$run->id}: {$status->label()}.", $run->id);

        if ($status !== CollectionStatus::Cancelled) {
            return null;
        }
        $collector = $run->collector()->with('user')->first();

        return fn () => $this->notifyCollector($collector, $request, 'collection_cancelled', 'Pickup cancelled.',
            "the pickup {$request->request_code} on {$this->when($request)} was cancelled. You no longer need to attend.", $notes);
    }

    // ------------------------------------------------------------ collector

    /**
     * A collector's progress update on their own run: on the way → arrived → collecting →
     * collected or partially collected; or missed with a reason. Collecting needs the actual
     * quantity; the resident can never complete their own pickup.
     *
     * @param  array{status: string, actual_weight?: ?float, actual_quantity?: ?float, notes?: ?string, failure_reason?: ?string, latitude?: ?float, longitude?: ?float}  $data
     */
    public function collectorUpdate(CollectionRun $run, User $collectorUser, array $data, ?UploadedFile $proof = null): CollectionRun
    {
        $next = CollectionStatus::from($data['status']);
        $written = null;

        try {
            $run = DB::transaction(function () use ($run, $collectorUser, $next, $data, $proof, &$written) {
                $run = CollectionRun::query()->lockForUpdate()->findOrFail($run->id);
                $request = CollectionRequest::query()->lockForUpdate()->findOrFail($run->collection_request_id);

                if (! $run->collection_status->collectorCanMoveTo($next)) {
                    $allowed = implode(', ', array_map(fn ($s) => $s->label(), $run->collection_status->collectorNextStatuses())) ?: 'none';
                    throw ValidationException::withMessages(['status' => "A run that is {$run->collection_status->label()} can't move to {$next->label()}. Allowed: {$allowed}."]);
                }
                $finished = in_array($next, [CollectionStatus::Collected, CollectionStatus::PartiallyCollected], true);
                if ($finished && empty($data['actual_weight']) && empty($data['actual_quantity'])) {
                    throw ValidationException::withMessages(['actual_quantity' => 'Record how much waste you collected.']);
                }
                if (in_array($next, [CollectionStatus::PartiallyCollected, CollectionStatus::Missed], true) && blank($data['failure_reason'] ?? null)) {
                    throw ValidationException::withMessages(['failure_reason' => 'Explain what could not be collected and why.']);
                }

                $stamp = match ($next) {
                    CollectionStatus::EnRoute => ['en_route_at' => now()],
                    CollectionStatus::Arrived => ['arrived_at' => now()],
                    CollectionStatus::Collecting => ['collecting_at' => now()],
                    CollectionStatus::Collected, CollectionStatus::PartiallyCollected => ['completed_at' => now(), 'actual_collection_date' => now()],
                    default => [],
                };
                if ($proof) {
                    $written = $this->storeProof($run, $proof);
                    $stamp['proof_image_path'] = $written;
                }
                $old = $run->collection_status;
                $run->forceFill($stamp + array_filter([
                    'collection_status' => $next,
                    'actual_weight' => $data['actual_weight'] ?? null,
                    'actual_quantity' => $data['actual_quantity'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'failure_reason' => $data['failure_reason'] ?? null,
                ], fn ($v) => $v !== null))->save();

                $tracking = match ($next) {
                    CollectionStatus::EnRoute => TrackingStatus::EnRoute,
                    CollectionStatus::Arrived => TrackingStatus::Arrived,
                    CollectionStatus::Collected, CollectionStatus::PartiallyCollected => TrackingStatus::Collected,
                    default => null,
                };
                if ($tracking) {
                    $run->trackingEvents()->create(['status' => $tracking, 'latitude' => $data['latitude'] ?? null, 'longitude' => $data['longitude'] ?? null, 'recorded_at' => now()]);
                }
                $this->requests->record($request, $collectorUser, 'status', $old, $next, $data['notes'] ?? $data['failure_reason'] ?? null, $run->id);

                $requestNext = match ($next) {
                    CollectionStatus::EnRoute => CollectionRequestStatus::InProgress,
                    CollectionStatus::Collected => CollectionRequestStatus::Completed,
                    CollectionStatus::PartiallyCollected => CollectionRequestStatus::PartiallyCompleted,
                    CollectionStatus::Missed => CollectionRequestStatus::Missed,
                    default => null,
                };
                if ($requestNext && $request->status !== $requestNext) {
                    if (in_array($requestNext, [CollectionRequestStatus::Completed, CollectionRequestStatus::PartiallyCompleted], true)) {
                        $request->forceFill(['completed_at' => now()]);
                    }
                    $this->requests->transition($request, $collectorUser, $requestNext, $data['failure_reason'] ?? null, $run->id);
                }
                if ($finished || $next === CollectionStatus::Missed) {
                    $run->assignments()->where('assignment_status', CollectionAssignmentStatus::Active->value)->update([
                        'assignment_status' => ($finished ? CollectionAssignmentStatus::Completed : CollectionAssignmentStatus::Released)->value,
                        'unassigned_at' => now(), 'updated_at' => now(),
                    ]);
                }

                return $run;
            });
        } catch (\Throwable $e) {
            if ($written) {
                Storage::disk('local')->delete($written);
            }
            throw $e;
        }

        $request = $run->collectionRequest()->first();
        if ($next === CollectionStatus::EnRoute) {
            $this->requests->notifyResident($request, 'collector_on_the_way', 'Your collector is on the way.', 'the collector has set off for your pickup. Please have your waste ready.', email: false);
        } elseif (in_array($next, [CollectionStatus::Collected, CollectionStatus::PartiallyCollected, CollectionStatus::Missed], true)) {
            $this->requests->notifyStatus($request, $data['failure_reason'] ?? null);
        }

        return $run->refresh();
    }

    public function proofUrl(CollectionRun $run): ?string
    {
        if (! $run->proof_image_path || ! Storage::disk('local')->exists($run->proof_image_path)) {
            return null;
        }

        return Storage::disk('local')->temporaryUrl($run->proof_image_path, now()->addMinutes(30));
    }

    // -------------------------------------------------------------- helpers

    private function checkCollector(int $collectorId, Carbon $date, int $slotId, ?int $ignoreRunId): Collector
    {
        $collector = Collector::query()->with('user')->lockForUpdate()->find($collectorId);
        $config = config('ecocycle.collection');

        if (! $collector || $collector->verification_status !== VerificationStatus::Verified || ! $collector->user?->isActive()
            || ! in_array($collector->availability_status, [CollectorAvailability::Available, CollectorAvailability::OnDuty], true)) {
            throw ValidationException::withMessages(['collector_id' => 'This collector is not available. Choose a verified collector who is available or on duty.']);
        }
        if ($this->load($collector->id, $ignoreRunId, $date, $slotId) >= $config['collector_max_per_slot']) {
            throw ValidationException::withMessages(['collector_id' => "{$collector->user->name} already has {$config['collector_max_per_slot']} pickups in this slot."]);
        }
        if ($this->load($collector->id, $ignoreRunId, $date) >= $config['collector_max_per_day']) {
            throw ValidationException::withMessages(['collector_id' => "{$collector->user->name} already has {$config['collector_max_per_day']} pickups that day."]);
        }

        return $collector;
    }

    private function checkVehicle(int $vehicleId, CollectionRequest $request, Collector $collector, Carbon $date, ?int $ignoreRunId): Vehicle
    {
        $vehicle = Vehicle::query()->lockForUpdate()->find($vehicleId);
        if (! $vehicle || ! in_array($vehicle->current_status, [VehicleStatus::Available, VehicleStatus::InService], true)) {
            throw ValidationException::withMessages(['vehicle_id' => 'This vehicle is not available (maintenance or retired).']);
        }
        if (! in_array($vehicle->vehicle_type, $request->request_type->allowedVehicleTypes(), true)) {
            $types = implode(', ', array_map(fn ($t) => $t->value, $request->request_type->allowedVehicleTypes()));
            throw ValidationException::withMessages(['vehicle_id' => "{$request->request_type->label()} needs one of: {$types}."]);
        }

        $sameSlot = CollectionRun::query()
            ->where('vehicle_id', $vehicle->id)
            ->whereDate('scheduled_date', $date->toDateString())
            ->where('pickup_time_slot_id', $request->pickup_time_slot_id)
            ->whereIn('collection_status', CollectionStatus::activeValues())
            ->when($ignoreRunId, fn ($q) => $q->whereKeyNot($ignoreRunId))
            ->with('collectionRequest')
            ->get();

        if ($sameSlot->contains(fn ($r) => $r->collector_id !== $collector->id)) {
            throw ValidationException::withMessages(['vehicle_id' => "{$vehicle->vehicle_code} is already out with another collector in this slot."]);
        }
        $load = $sameSlot->sum(fn ($r) => $this->estimatedKg($r->collectionRequest)) + $this->estimatedKg($request);
        if ($load > (float) $vehicle->capacity) {
            throw ValidationException::withMessages(['vehicle_id' => "{$vehicle->vehicle_code} can carry ".(float) $vehicle->capacity.' kg; this slot would need about '.round($load).' kg.']);
        }

        return $vehicle;
    }

    /** Live runs of a collector on a date (and slot). */
    private function load(int $collectorId, ?int $ignoreRunId, Carbon $date, ?int $slotId = null): int
    {
        return CollectionRun::query()
            ->where('collector_id', $collectorId)
            ->whereDate('scheduled_date', $date->toDateString())
            ->when($slotId, fn ($q) => $q->where('pickup_time_slot_id', $slotId))
            ->whereIn('collection_status', CollectionStatus::activeValues())
            ->when($ignoreRunId, fn ($q) => $q->whereKeyNot($ignoreRunId))
            ->count();
    }

    private function estimatedKg(?CollectionRequest $request): float
    {
        if (! $request || $request->estimated_quantity === null) {
            return 0.0;
        }
        $quantity = (float) $request->estimated_quantity;

        return match ($request->quantity_unit) {
            'item' => $quantity * (float) config('ecocycle.collection.kg_per_item'),
            'liter' => $quantity * (float) config('ecocycle.collection.kg_per_liter'),
            default => $quantity,
        };
    }

    private function endRun(CollectionRun $run, CollectionStatus $status, CollectionAssignmentStatus $assignment, ?string $notes): void
    {
        $run->forceFill(['collection_status' => $status, 'failure_reason' => $status === CollectionStatus::Missed ? $notes : $run->failure_reason]
            + (in_array($status, [CollectionStatus::Collected, CollectionStatus::PartiallyCollected], true) ? ['completed_at' => now()] : []))->save();
        $run->assignments()->where('assignment_status', CollectionAssignmentStatus::Active->value)
            ->update(['assignment_status' => $assignment->value, 'unassigned_at' => now(), 'updated_at' => now()]);
    }

    private function storeProof(CollectionRun $run, UploadedFile $file): string
    {
        $bytes = (string) @file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($bytes);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
        if (! $ext) {
            throw ValidationException::withMessages(['proof_image' => 'The photo must be a JPG, PNG or WebP image.']);
        }
        $path = self::PROOF_DIR.'/'.$run->id.'/'.Str::uuid()->toString().'.'.$ext;
        Storage::disk('local')->put($path, $bytes);

        return $path;
    }

    private function when(CollectionRequest $request): string
    {
        $slot = $request->timeSlot()->first();

        return trim($request->requested_date?->format('D j M Y').($slot ? ", {$slot->name} {$slot->window()}" : ''));
    }

    private function notifyCollector(?Collector $collector, CollectionRequest $request, string $event, string $headline, string $intro, ?string $reason = null, ?string $dedupeKey = null): void
    {
        $this->notifier->send($collector?->user, $request, $event, $headline, $intro, '/collector/collections', $reason,
            data: ['collection_request_id' => $request->id], dedupeKey: $dedupeKey);
    }
}
