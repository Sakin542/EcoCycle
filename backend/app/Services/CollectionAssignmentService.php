<?php

namespace App\Services;

use App\Enums\BinTaskStatus;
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
use App\Models\PickupTimeSlot;
use App\Models\SmartBinCollectionTask;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\PickupAssignedNotification;
use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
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
        private readonly ProofCheckService $proofChecks,
        private readonly VehicleAvailabilityService $availability,
    ) {}

    // ---------------------------------------------------------------- queries

    /**
     * Collectors who can take work, with their load on a date and slot.
     *
     * @return Collection<int, array{collector: Collector, day_load: int, slot_load: int, available: bool}>
     */
    public function collectorOptions(?Carbon $date = null, ?int $slotId = null, ?int $residentId = null): Collection
    {
        $config = config('ecocycle.collection');

        return Collector::query()
            ->with(['user.roles.permissions', 'vehicles' => fn ($q) => $q->wherePivotNull('released_at')])
            ->withCount('openCollections')
            ->where('verification_status', VerificationStatus::Verified->value)
            ->whereIn('availability_status', [CollectorAvailability::Available->value, CollectorAvailability::OnDuty->value])
            ->whereHas('user', fn ($u) => $u->where('status', 'active'))
            // STEP 11: the collector permission is required, and nobody collects their own request.
            ->when($residentId, fn ($q) => $q->where('user_id', '!=', $residentId))
            ->get()
            ->filter(fn (Collector $c) => $c->isEligible())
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

    /**
     * Every vehicle that is not retired or archived, with whether it can be used on the date
     * and slot and, if not, why (STEP 12: VehicleAvailabilityService). The form shows
     * unavailable ones disabled with the reason.
     *
     * @return Collection<int, array{vehicle: Vehicle, available: bool, reason: ?string, warnings: list<string>}>
     */
    public function vehicleOptions(?Carbon $date = null, ?int $slotId = null): Collection
    {
        $slot = $slotId ? PickupTimeSlot::find($slotId) : null;

        return Vehicle::query()->where('current_status', '!=', VehicleStatus::Retired->value)->orderBy('vehicle_code')->get()
            ->map(function (Vehicle $v) use ($date, $slot) {
                $check = $this->availability->check($v, $date, $slot);

                return ['vehicle' => $v, 'available' => $check['available'], 'reason' => $check['reasons'][0] ?? null, 'warnings' => $check['warnings']];
            });
    }

    /** The signed-in collector's runs. @param array<string, mixed> $filters */
    public function paginateForCollector(Collector $collector, array $filters): LengthAwarePaginator
    {
        $today = Carbon::now(config('ecocycle.collection.timezone'))->toDateString();

        return CollectionRun::query()
            ->where('collector_id', $collector->id)
            ->with(['collectionRequest' => fn ($q) => $q->with(['category', 'item', 'address', 'timeSlot', 'user']), 'vehicle', 'timeSlot'])
            // Today: everything planned for today plus overdue runs still open (STEP 11).
            ->when(($filters['scope'] ?? 'today') === 'today', fn ($q) => $q->where(fn ($w) => $w->whereDate('scheduled_date', $today)
                ->orWhere(fn ($o) => $o->whereDate('scheduled_date', '<', $today)->whereIn('collection_status', CollectionStatus::activeValues()))))
            ->when(($filters['scope'] ?? 'today') === 'upcoming', fn ($q) => $q->whereDate('scheduled_date', '>', $today)->whereIn('collection_status', CollectionStatus::activeValues()))
            // History: finished, failed or cancelled runs ('past' is the STEP 10 name).
            ->when(in_array($filters['scope'] ?? 'today', ['history', 'past'], true), fn ($q) => $q->whereNotIn('collection_status', CollectionStatus::activeValues())->orderByDesc('scheduled_date'))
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
        $notices = DB::transaction(fn () => $this->assignLocked($request, $actor, $collectorId, $vehicleId, $notes));

        foreach ($notices as $notice) {
            $notice();
        }

        return $request->refresh();
    }

    /**
     * The checks and writes of assign(), inside the CALLER's transaction, without sending
     * anything: returns the notices to send once that transaction commits. STEP 13 route
     * assignment runs this for every stop in one transaction, so a route is assigned all or
     * nothing and no one is told about a pickup that was rolled back.
     *
     * @return list<Closure>
     */
    public function assignLocked(CollectionRequest $request, User $actor, int $collectorId, ?int $vehicleId = null, ?string $notes = null): array
    {
        $notices = [];

        (function () use ($request, $actor, $collectorId, $vehicleId, $notes, &$notices) {
            $request = CollectionRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! in_array($request->status, [CollectionRequestStatus::Approved, CollectionRequestStatus::Scheduled, CollectionRequestStatus::Assigned], true)) {
                throw ValidationException::withMessages(['collector_id' => "A {$request->status->label()} request can't be assigned. Approve and schedule it first."]);
            }

            $run = $request->collections()->whereIn('collection_status', CollectionStatus::activeValues())->lockForUpdate()->latest('id')->first();
            if ($run && in_array($run->collection_status, [CollectionStatus::EnRoute, CollectionStatus::Arrived, CollectionStatus::Collecting], true)) {
                throw ValidationException::withMessages(['collector_id' => 'The collector is already on the way. Reassign after this run ends.']);
            }

            $date = Carbon::parse($request->requested_date->toDateString());
            $collector = $this->checkCollector($collectorId, $date, (int) $request->pickup_time_slot_id, $run?->id, $request->user_id);
            $vehicleId ??= $run?->vehicle_id;
            // STEP 11: default to the collector's current vehicle when it is usable for this pickup.
            // An expired document blocks only a NEW vehicle on this pickup; one it already has stays.
            $vehicle = $vehicleId ? $this->checkVehicle($vehicleId, $request, $collector, $date, $run?->id, $vehicleId !== $run?->vehicle_id) : $this->usableCurrentVehicle($collector, $request, $date, $run?->id);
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
                $notices[] = function () use ($request, $collector) {
                    $this->requests->notifyResident($request, 'collector_assigned', 'Collector assigned.',
                        "{$collector->user->name} will collect your waste on {$this->when($request)}.", email: false);
                    // The email is the existing pickup template, queued (STEP 11).
                    $request->user()->first()?->notify(new PickupAssignedNotification($request->request_code, $collector->user->name, $this->when($request)));
                };
            }
        })();

        return $notices;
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
            $this->checkCollector($collector->id, $date, (int) $request->pickup_time_slot_id, $run->id, $request->user_id);
            if ($run->vehicle_id) {
                $this->checkVehicle($run->vehicle_id, $request, $collector, $date, $run->id, checkDocuments: false);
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
    public function collectorUpdate(CollectionRun $run, User $collectorUser, array $data, ?UploadedFile $proof = null, bool $completing = false): CollectionRun
    {
        $next = CollectionStatus::from($data['status']);
        $written = null;

        try {
            $run = DB::transaction(function () use ($run, $collectorUser, $next, $data, $proof, $completing, &$written) {
                $run = CollectionRun::query()->lockForUpdate()->findOrFail($run->id);
                $request = CollectionRequest::query()->lockForUpdate()->findOrFail($run->collection_request_id);

                // Completing with proof may also come straight from on the way or arrived (STEP 11).
                $shortcut = $completing && in_array($run->collection_status, [CollectionStatus::EnRoute, CollectionStatus::Arrived], true);
                if (! $run->collection_status->collectorCanMoveTo($next) && ! $shortcut) {
                    $allowed = implode(', ', array_map(fn ($s) => $s->label(), $run->collection_status->collectorNextStatuses())) ?: 'none';
                    throw ValidationException::withMessages(['status' => "A run that is {$run->collection_status->label()} can't move to {$next->label()}. Allowed: {$allowed}."]);
                }
                $finished = in_array($next, [CollectionStatus::Collected, CollectionStatus::PartiallyCollected], true);
                if ($finished && ! $proof) {
                    // STEP 11: collecting needs a weight and a proof photo (POST .../complete).
                    throw ValidationException::withMessages(['status' => 'Mark the pickup collected with its weight and a proof photo (complete).']);
                }
                if ($finished && empty($data['actual_weight'])) {
                    throw ValidationException::withMessages(['actual_weight' => 'Record the weight collected, in kg.']);
                }
                if ($next === CollectionStatus::EnRoute && $run->scheduled_date && $run->scheduled_date->toDateString() > Carbon::now(config('ecocycle.collection.timezone'))->toDateString()) {
                    throw ValidationException::withMessages(['status' => 'This pickup is planned for '.$run->scheduled_date->format('j M Y').'. It can\'t be started earlier.']);
                }
                if (in_array($next, [CollectionStatus::PartiallyCollected, CollectionStatus::Missed], true) && blank($data['failure_reason'] ?? null)) {
                    throw ValidationException::withMessages(['failure_reason' => 'Explain what could not be collected and why.']);
                }

                $stamp = match ($next) {
                    CollectionStatus::EnRoute => ['en_route_at' => now()],
                    CollectionStatus::Arrived => ['arrived_at' => now()],
                    CollectionStatus::Collecting => ['collecting_at' => now()],
                    CollectionStatus::Collected, CollectionStatus::PartiallyCollected => ['completed_at' => now(), 'actual_collection_date' => now()],
                    CollectionStatus::Delivered => ['delivered_at' => now()],
                    CollectionStatus::Missed => ['failed_at' => now()],
                    default => [],
                };
                if ($proof) {
                    [$written, $auto] = $this->acceptProof($run, $proof, $data);
                    $stamp += [
                        'proof_image_path' => $written,
                        'proof_latitude' => $auto['latitude'],
                        'proof_longitude' => $auto['longitude'],
                        'proof_hash' => $auto['hash'],
                        'proof_checks' => $auto['checks'],
                        'verification_status' => VerificationStatus::Pending,
                        'verified_by' => null, 'verified_at' => null, 'verification_note' => null,
                    ];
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
                    CollectionStatus::Delivered => TrackingStatus::Delivered,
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

    /**
     * The collector marks the pickup collected (or partly collected, with a reason): the
     * weight in kg and a proof photo are required, location and notes optional. After a
     * staff rejection, the same call replaces the proof for a new check.
     *
     * @param  array{actual_weight: float, actual_quantity?: ?float, partial?: bool, failure_reason?: ?string, notes?: ?string, latitude?: ?float, longitude?: ?float}  $data
     */
    public function complete(CollectionRun $run, User $collectorUser, array $data, UploadedFile $photo): CollectionRun
    {
        $run->refresh();
        if (in_array($run->collection_status, [CollectionStatus::Collected, CollectionStatus::PartiallyCollected, CollectionStatus::Delivered], true)) {
            return $this->resubmitProof($run, $collectorUser, $data, $photo);
        }
        if (! in_array($run->collection_status, [CollectionStatus::EnRoute, CollectionStatus::Arrived, CollectionStatus::Collecting], true)) {
            throw ValidationException::withMessages(['status' => "Start the pickup before marking it collected. It is {$run->collection_status->label()}."]);
        }
        $next = ! empty($data['partial']) ? CollectionStatus::PartiallyCollected : CollectionStatus::Collected;

        return $this->collectorUpdate($run, $collectorUser, ['status' => $next->value] + $data, $photo, completing: true);
    }

    /** Staff check of the proof photo. Rejecting needs a note; nobody checks their own pickup. */
    public function verifyProof(CollectionRequest $request, User $actor, VerificationStatus $decision, ?string $note): CollectionRun
    {
        if ($decision === VerificationStatus::Pending) {
            throw ValidationException::withMessages(['decision' => 'Choose verified or rejected.']);
        }
        if ($decision === VerificationStatus::Rejected && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Tell the collector what is wrong with the proof.']);
        }

        $run = DB::transaction(function () use ($request, $actor, $decision, $note) {
            $run = $request->collections()->where('verification_status', VerificationStatus::Pending->value)->lockForUpdate()->latest('id')->first();
            if (! $run) {
                throw ValidationException::withMessages(['decision' => 'There is no proof waiting for a check on this pickup.']);
            }
            abort_if($run->collector()->value('user_id') === $actor->id, 403, 'You cannot verify your own pickup.');

            $run->forceFill(['verification_status' => $decision, 'verified_by' => $actor->id, 'verified_at' => now(), 'verification_note' => $note ?: null])->save();
            $this->requests->record($request, $actor, 'note', $request->status, $request->status,
                'Proof '.($decision === VerificationStatus::Verified ? 'verified' : 'rejected').($note ? ": {$note}" : '.'), $run->id);

            return $run;
        });

        $this->notifyCollector($run->collector()->with('user')->first(), $request, 'collection_proof_'.$decision->value,
            $decision === VerificationStatus::Verified ? 'Pickup proof verified.' : 'Pickup proof needs correcting.',
            $decision === VerificationStatus::Verified ? "your proof for {$request->request_code} was checked and accepted."
                : "your proof for {$request->request_code} was not accepted. Please send a corrected photo and weight.",
            $note, email: false);

        return $run->refresh();
    }

    public function proofUrl(CollectionRun $run): ?string
    {
        if (! $run->proof_image_path || ! Storage::disk('local')->exists($run->proof_image_path)) {
            return null;
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');

        return $disk->temporaryUrl($run->proof_image_path, now()->addMinutes(30));
    }

    // -------------------------------------------------------------- helpers

    private function checkCollector(int $collectorId, Carbon $date, int $slotId, ?int $ignoreRunId, ?int $residentId = null): Collector
    {
        $collector = Collector::query()->with('user.roles.permissions')->lockForUpdate()->find($collectorId);
        $config = config('ecocycle.collection');

        if (! $collector || ! $collector->isEligible()) {
            throw ValidationException::withMessages(['collector_id' => 'This collector is not available. Choose a verified collector who is available or on duty.']);
        }
        if ($residentId !== null && $collector->user_id === $residentId) {
            throw ValidationException::withMessages(['collector_id' => 'A collector cannot be given their own pickup request.']);
        }
        if ($this->load($collector->id, $ignoreRunId, $date, $slotId) >= $config['collector_max_per_slot']) {
            throw ValidationException::withMessages(['collector_id' => "{$collector->user->name} already has {$config['collector_max_per_slot']} pickups in this slot."]);
        }
        if ($this->load($collector->id, $ignoreRunId, $date) >= $config['collector_max_per_day']) {
            throw ValidationException::withMessages(['collector_id' => "{$collector->user->name} already has {$config['collector_max_per_day']} pickups that day."]);
        }

        return $collector;
    }

    private function checkVehicle(int $vehicleId, CollectionRequest $request, Collector $collector, Carbon $date, ?int $ignoreRunId, bool $checkDocuments = true): Vehicle
    {
        $vehicle = Vehicle::withTrashed()->lockForUpdate()->find($vehicleId);
        if (! $vehicle) {
            throw ValidationException::withMessages(['vehicle_id' => 'This vehicle does not exist.']);
        }
        // STEP 12: status, maintenance, documents and other work at this time, in one place.
        $reason = $this->availability->reason($vehicle, $date, $request->timeSlot, [
            'ignore_run_id' => $ignoreRunId, 'collector_id' => $collector->id, 'collector_user_id' => $collector->user_id, 'check_documents' => $checkDocuments,
        ]);
        if ($reason) {
            throw ValidationException::withMessages(['vehicle_id' => $reason]);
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
        // STEP 16: bin collection tasks on this vehicle that day (same slot, or no slot) count too.
        $load = $sameSlot->sum(fn ($r) => $this->estimatedKg($r->collectionRequest)) + $this->estimatedKg($request)
            + $this->binTaskKg($vehicle->id, $date, $request->pickup_time_slot_id);
        if ($load > (float) $vehicle->capacity) {
            throw ValidationException::withMessages(['vehicle_id' => "{$vehicle->vehicle_code} can carry ".(float) $vehicle->capacity.' kg; this slot would need about '.round($load).' kg.']);
        }

        return $vehicle;
    }

    /** Live runs of a collector on a date (and slot), plus their planned bin tasks (STEP 16). */
    private function load(int $collectorId, ?int $ignoreRunId, Carbon $date, ?int $slotId = null, ?int $ignoreTaskId = null): int
    {
        return CollectionRun::query()
            ->where('collector_id', $collectorId)
            ->whereDate('scheduled_date', $date->toDateString())
            ->when($slotId, fn ($q) => $q->where('pickup_time_slot_id', $slotId))
            ->whereIn('collection_status', CollectionStatus::activeValues())
            ->when($ignoreRunId, fn ($q) => $q->whereKeyNot($ignoreRunId))
            ->count()
            + SmartBinCollectionTask::query()
                ->where('collector_id', $collectorId)
                ->whereDate('planned_date', $date->toDateString())
                ->when($slotId, fn ($q) => $q->where('pickup_time_slot_id', $slotId))
                ->whereIn('status', [BinTaskStatus::Planned->value, BinTaskStatus::InProgress->value])
                ->when($ignoreTaskId, fn ($q) => $q->whereKeyNot($ignoreTaskId))
                ->count();
    }

    /**
     * STEP 16: may this collector take one more job (a bin task) that day / slot? NULL = yes,
     * otherwise the reason. The same limits as pickups.
     */
    public function collectorLimitReason(Collector $collector, Carbon $date, ?int $slotId, ?int $ignoreTaskId = null): ?string
    {
        $config = config('ecocycle.collection');
        $collector->loadMissing('user.roles.permissions');
        if (! $collector->isEligible()) {
            return 'This collector is not available. Choose a verified collector who is available or on duty.';
        }
        if ($slotId && $this->load($collector->id, null, $date, $slotId, $ignoreTaskId) >= $config['collector_max_per_slot']) {
            return "{$collector->user->name} already has {$config['collector_max_per_slot']} jobs in this slot.";
        }
        if ($this->load($collector->id, null, $date, null, $ignoreTaskId) >= $config['collector_max_per_day']) {
            return "{$collector->user->name} already has {$config['collector_max_per_day']} jobs that day.";
        }

        return null;
    }

    /**
     * STEP 16: estimated kg a vehicle already carries that day: pickups (in the slot, or all day
     * when no slot) and bin tasks. Estimates.
     */
    public function vehicleLoadKg(int $vehicleId, Carbon $date, ?int $slotId, ?int $ignoreTaskId = null): float
    {
        $pickups = CollectionRun::query()
            ->where('vehicle_id', $vehicleId)
            ->whereDate('scheduled_date', $date->toDateString())
            ->when($slotId, fn ($q) => $q->where('pickup_time_slot_id', $slotId))
            ->whereIn('collection_status', CollectionStatus::activeValues())
            ->with('collectionRequest')->get()
            ->sum(fn ($r) => $this->estimatedKg($r->collectionRequest));

        return $pickups + $this->binTaskKg($vehicleId, $date, $slotId, $ignoreTaskId);
    }

    /** Estimated kg of planned bin tasks on a vehicle that day (same slot, or without a slot). */
    private function binTaskKg(int $vehicleId, Carbon $date, ?int $slotId, ?int $ignoreTaskId = null): float
    {
        return (float) SmartBinCollectionTask::query()
            ->where('vehicle_id', $vehicleId)
            ->whereDate('planned_date', $date->toDateString())
            ->whereIn('status', [BinTaskStatus::Planned->value, BinTaskStatus::InProgress->value])
            ->when($slotId, fn ($q) => $q->where(fn ($w) => $w->whereNull('pickup_time_slot_id')->orWhere('pickup_time_slot_id', $slotId)))
            ->when($ignoreTaskId, fn ($q) => $q->whereKeyNot($ignoreTaskId))
            ->sum('estimated_load_kg');
    }

    public function estimatedKg(?CollectionRequest $request): float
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

    /** A corrected proof after a rejection: new photo and weight, back to pending. */
    private function resubmitProof(CollectionRun $run, User $collectorUser, array $data, UploadedFile $photo): CollectionRun
    {
        $written = null;
        try {
            DB::transaction(function () use ($run, $collectorUser, $data, $photo, &$written) {
                $run = CollectionRun::query()->lockForUpdate()->findOrFail($run->id);
                if ($run->verification_status !== VerificationStatus::Rejected) {
                    throw ValidationException::withMessages(['photo' => 'A new proof can only be sent after staff reject the current one.']);
                }
                if ($run->proof_hash && hash_file('sha256', $photo->getRealPath()) === $run->proof_hash) {
                    throw ValidationException::withMessages(['photo' => 'This is the same photo that was rejected. Take a new one.']);
                }
                [$written, $auto] = $this->acceptProof($run, $photo, $data);
                // The old file is kept; audit_logs records the previous path.
                $run->forceFill(['proof_hash' => $auto['hash'], 'proof_checks' => $auto['checks']] + array_filter([
                    'proof_image_path' => $written,
                    'proof_latitude' => $auto['latitude'],
                    'proof_longitude' => $auto['longitude'],
                    'actual_weight' => $data['actual_weight'] ?? null,
                    'actual_quantity' => $data['actual_quantity'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ], fn ($v) => $v !== null) + ['verification_status' => VerificationStatus::Pending, 'verified_by' => null, 'verified_at' => null])->save();
                $request = $run->collectionRequest()->first();
                $this->requests->record($request, $collectorUser, 'note', $request->status, $request->status, 'Corrected proof submitted.', $run->id);
            });
        } catch (\Throwable $e) {
            if ($written) {
                Storage::disk('local')->delete($written);
            }
            throw $e;
        }

        return $run->refresh();
    }

    /**
     * Stores a proof photo and runs the automatic checks (ProofCheckService). A reused photo
     * is refused; the caller's transaction and catch remove the stored file then.
     *
     * @return array{0: string, 1: array{hash: string, latitude: ?float, longitude: ?float, checks: array<string, mixed>}}
     */
    private function acceptProof(CollectionRun $run, UploadedFile $photo, array $data): array
    {
        $path = $this->storeProof($run, $photo);
        try {
            $bytes = (string) file_get_contents($photo->getRealPath());
            $mime = getimagesizefromstring($bytes)['mime'] ?? 'image/jpeg';
            $auto = $this->proofChecks->check($run, $bytes, $mime, $photo->getRealPath(),
                isset($data['latitude']) ? (float) $data['latitude'] : null, isset($data['longitude']) ? (float) $data['longitude'] : null);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        return [$path, $auto];
    }

    /** The collector's current vehicle if it can take this pickup now; otherwise none. */
    private function usableCurrentVehicle(Collector $collector, CollectionRequest $request, Carbon $date, ?int $ignoreRunId): ?Vehicle
    {
        $current = $collector->currentVehicle();
        if (! $current) {
            return null;
        }
        try {
            return $this->checkVehicle($current->id, $request, $collector, $date, $ignoreRunId);
        } catch (ValidationException) {
            return null;
        }
    }

    private function storeProof(CollectionRun $run, UploadedFile $file): string
    {
        $bytes = (string) @file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($bytes);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
        // It must decode as the image it claims to be, not just carry an image header.
        if ($ext && @imagecreatefromstring($bytes) === false) {
            $ext = null;
        }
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

    private function notifyCollector(?Collector $collector, CollectionRequest $request, string $event, string $headline, string $intro, ?string $reason = null, ?string $dedupeKey = null, bool $email = true): void
    {
        $this->notifier->send($collector?->user, $request, $event, $headline, $intro, '/collector/pickups', $reason,
            data: ['collection_request_id' => $request->id], email: $email, dedupeKey: $dedupeKey);
    }
}
