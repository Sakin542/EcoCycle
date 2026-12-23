<?php

namespace App\Services;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Models\Address;
use App\Models\CollectionRequest;
use App\Models\PickupTimeSlot;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pickup dates and time slots (STEP 10): availability, transactional slot reservation,
 * approval, scheduling and rescheduling.
 *
 * Capacity: a slot may hold `capacity` requests per date, counting requests whose status
 * still holds a booking (pending … in_progress). reserve() locks the slot row and counts
 * inside the caller's transaction, so two people can't take the last place at once. The
 * frontend's view of availability is never trusted.
 */
class CollectionSchedulingService
{
    public function __construct(
        private readonly CollectionRequestService $requests,
        private readonly CollectionAssignmentService $assignments,
    ) {}

    /** "Today" in the service timezone. */
    public function today(): Carbon
    {
        return Carbon::now(config('ecocycle.collection.timezone'))->startOfDay();
    }

    /**
     * Every active slot on a date, with how many places are left and, when it can't be
     * booked, why.
     *
     * @return Collection<int, array{slot: PickupTimeSlot, booked: int, remaining: int, available: bool, reason: ?string}>
     */
    public function availability(Carbon $date, ?Address $address = null, ?int $ignoreRequestId = null): Collection
    {
        $slots = PickupTimeSlot::query()->active()->orderBy('sort_order')->orderBy('start_time')->get();
        $booked = CollectionRequest::query()
            ->holdingSlot()
            ->whereDate('requested_date', $date->toDateString())
            ->whereIn('pickup_time_slot_id', $slots->pluck('id'))
            ->when($ignoreRequestId, fn ($q) => $q->whereKeyNot($ignoreRequestId))
            ->selectRaw('pickup_time_slot_id, COUNT(*) AS total')
            ->groupBy('pickup_time_slot_id')
            ->pluck('total', 'pickup_time_slot_id');

        return $slots->map(function (PickupTimeSlot $slot) use ($date, $address, $booked) {
            $count = (int) ($booked[$slot->id] ?? 0);
            $reason = $this->unavailableReason($slot, $date, $address, $count);

            return [
                'slot' => $slot,
                'booked' => $count,
                'remaining' => max(0, $slot->capacity - $count),
                'available' => $reason === null,
                'reason' => $reason,
            ];
        })->values();
    }

    /**
     * Checks one slot on one date for one address and holds the place. Must run inside a
     * transaction: it locks the slot row until the caller commits.
     */
    public function reserve(int $slotId, Carbon $date, Address $address, ?int $ignoreRequestId = null, string $field = 'pickup_time_slot_id'): PickupTimeSlot
    {
        $slot = PickupTimeSlot::query()->lockForUpdate()->find($slotId);
        if (! $slot || ! $slot->is_active) {
            throw ValidationException::withMessages([$field => 'This time slot is not available. Choose another one.']);
        }

        $count = CollectionRequest::query()
            ->holdingSlot()
            ->where('pickup_time_slot_id', $slot->id)
            ->whereDate('requested_date', $date->toDateString())
            ->when($ignoreRequestId, fn ($q) => $q->whereKeyNot($ignoreRequestId))
            ->count();

        if ($reason = $this->unavailableReason($slot, $date, $address, $count)) {
            throw ValidationException::withMessages([$field => $reason]);
        }

        return $slot;
    }

    // ------------------------------------------------------------ staff actions

    public function approve(CollectionRequest $request, User $actor, ?string $notes = null): CollectionRequest
    {
        return $this->locked($request, function (CollectionRequest $request) use ($actor, $notes) {
            $this->expect($request, [CollectionRequestStatus::Pending], 'approved');
            $request->forceFill(['approved_by' => $actor->id, 'approved_at' => now()]);
            $this->requests->transition($request, $actor, CollectionRequestStatus::Approved, $notes);
        }, notify: fn (CollectionRequest $r) => $this->requests->notifyResident($r, 'collection_approved', 'Pickup request approved.',
            "your pickup request is approved for {$this->when($r)}. We will confirm the schedule soon."));
    }

    public function reject(CollectionRequest $request, User $actor, string $reason): CollectionRequest
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Give a reason; the resident will see it.']);
        }

        return $this->locked($request, function (CollectionRequest $request) use ($actor, $reason) {
            $this->expect($request, [CollectionRequestStatus::Pending, CollectionRequestStatus::Approved], 'rejected');
            $request->forceFill(['rejection_reason' => $reason]);
            $this->requests->transition($request, $actor, CollectionRequestStatus::Rejected, $reason);
        }, notify: fn (CollectionRequest $r) => $this->requests->notifyResident($r, 'collection_rejected', 'Pickup request not accepted.',
            'we could not accept your pickup request.', $reason));
    }

    /**
     * Confirms the pickup date and slot (optionally a different one, checked for capacity).
     * A pending request is approved on the way.
     */
    public function schedule(CollectionRequest $request, User $actor, ?string $date = null, ?int $slotId = null, ?string $notes = null): CollectionRequest
    {
        return $this->locked($request, function (CollectionRequest $request) use ($actor, $date, $slotId, $notes) {
            $this->expect($request, [CollectionRequestStatus::Pending, CollectionRequestStatus::Approved], 'scheduled');
            if ($request->status === CollectionRequestStatus::Pending) {
                $request->forceFill(['approved_by' => $actor->id, 'approved_at' => now()]);
                $this->requests->transition($request, $actor, CollectionRequestStatus::Approved, 'Approved while scheduling.');
            }

            $this->move($request, $date, $slotId);
            $request->forceFill(['scheduled_at' => now()]);
            $this->requests->transition($request, $actor, CollectionRequestStatus::Scheduled, $notes);
        }, notify: fn (CollectionRequest $r) => $this->requests->notifyResident($r, 'pickup_scheduled', 'Pickup scheduled.',
            "your pickup is scheduled for {$this->when($r)}.", rows: ['Date' => $this->when($r)]));
    }

    /**
     * Moves a pickup to another date and/or slot. An assigned collector keeps the job when
     * they are still free at the new time; otherwise the assignment is released and the
     * request waits for a new collector. A missed request becomes scheduled again.
     */
    public function reschedule(CollectionRequest $request, User $actor, string $date, int $slotId, ?string $reason = null): CollectionRequest
    {
        $collectorNotice = null;

        $request = $this->locked($request, function (CollectionRequest $request) use ($actor, $date, $slotId, $reason, &$collectorNotice) {
            $this->expect($request, [CollectionRequestStatus::Approved, CollectionRequestStatus::Scheduled, CollectionRequestStatus::Assigned, CollectionRequestStatus::Missed], 'rescheduled');

            $old = $this->when($request);
            $wasMissed = $request->status === CollectionRequestStatus::Missed;
            $this->move($request, $date, $slotId);
            if ($old === $this->when($request) && ! $wasMissed) {
                throw ValidationException::withMessages(['scheduled_date' => 'The pickup is already booked for that date and slot.']);
            }

            $request->forceFill(['reschedule_count' => $request->reschedule_count + 1, 'scheduled_at' => now()])->save();
            $this->requests->record($request, $actor, 'rescheduled', $request->status, $request->status, trim("{$old} → {$this->when($request)}. ".($reason ?? '')));

            if ($wasMissed) {
                $this->requests->transition($request, $actor, CollectionRequestStatus::Scheduled, 'Rescheduled after a missed pickup.');
            }

            // The collector's run moves with the request, or is released if they are not free.
            $run = $request->collections()->whereIn('collection_status', CollectionStatus::activeValues())->latest('id')->first();
            if ($run) {
                $collectorNotice = $this->assignments->followReschedule($run, $request, $actor);
            }
        }, notify: fn (CollectionRequest $r) => $this->requests->notifyResident($r, 'pickup_rescheduled', 'Pickup rescheduled.',
            "your pickup has moved to {$this->when($r)}.", $reason, ['New date' => $this->when($r)], dedupeKey: "pickup_rescheduled:{$r->requested_date?->toDateString()}:{$r->pickup_time_slot_id}"));

        $collectorNotice?->__invoke();

        return $request;
    }

    /**
     * Staff status changes that are not scheduling moves: cancel, mark missed, or close an
     * in-progress pickup. Live runs follow the request.
     */
    public function changeStatus(CollectionRequest $request, User $actor, CollectionRequestStatus $next, ?string $notes = null): CollectionRequest
    {
        $after = null;

        $request = $this->locked($request, function (CollectionRequest $request) use ($actor, $next, $notes, &$after) {
            if (! in_array($next, $request->status->staffNextStatuses(), true)) {
                $allowed = implode(', ', array_map(fn ($s) => $s->label(), $request->status->staffNextStatuses())) ?: 'none (final status)';
                throw ValidationException::withMessages(['status' => "A {$request->status->label()} request can't move to {$next->label()} here. Allowed: {$allowed}."]);
            }
            if (in_array($next, [CollectionRequestStatus::Cancelled, CollectionRequestStatus::Missed], true) && blank($notes)) {
                throw ValidationException::withMessages(['notes' => 'Give a reason for this change.']);
            }

            $after = $this->assignments->closeActiveRun($request, $actor, match ($next) {
                CollectionRequestStatus::Completed => CollectionStatus::Collected,
                CollectionRequestStatus::PartiallyCompleted => CollectionStatus::PartiallyCollected,
                CollectionRequestStatus::Missed => CollectionStatus::Missed,
                default => CollectionStatus::Cancelled,
            }, $notes);

            $extra = match ($next) {
                CollectionRequestStatus::Cancelled => ['cancelled_at' => now(), 'cancellation_reason' => $notes],
                CollectionRequestStatus::Completed, CollectionRequestStatus::PartiallyCompleted => ['completed_at' => now()],
                default => [],
            };
            $request->forceFill($extra);
            $this->requests->transition($request, $actor, $next, $notes);
        }, notify: fn (CollectionRequest $r) => $this->requests->notifyStatus($r, $notes));

        $after?->__invoke();

        return $request;
    }

    // ------------------------------------------------------------ helpers

    /** "Mon 4 Jan 2027, Morning 08:00–10:00". */
    public function when(CollectionRequest $request): string
    {
        $slot = $request->relationLoaded('timeSlot') ? $request->timeSlot : $request->timeSlot()->first();

        return trim(($request->requested_date?->format('D j M Y') ?? '').($slot ? ", {$slot->name} {$slot->window()}" : ''));
    }

    /** Re-reserves when the date or slot changes. Runs inside the caller's transaction. */
    private function move(CollectionRequest $request, ?string $date, ?int $slotId): void
    {
        $newDate = $date ? Carbon::parse($date, config('ecocycle.collection.timezone'))->startOfDay() : Carbon::parse($request->requested_date->toDateString(), config('ecocycle.collection.timezone'));
        $newSlot = $slotId ?? $request->pickup_time_slot_id;
        if (! $newSlot) {
            throw ValidationException::withMessages(['pickup_time_slot_id' => 'Choose a time slot.']);
        }

        $changed = $newSlot !== $request->pickup_time_slot_id || $newDate->toDateString() !== $request->requested_date?->toDateString();
        if ($changed || $request->status === CollectionRequestStatus::Missed) {
            $address = $request->address()->first();
            $this->reserve($newSlot, $newDate, $address, $request->id, $date ? 'scheduled_date' : 'pickup_time_slot_id');
            $request->forceFill(['requested_date' => $newDate->toDateString(), 'pickup_time_slot_id' => $newSlot])->save();
        }
        $request->unsetRelation('timeSlot');
    }

    /** @param list<CollectionRequestStatus> $allowed */
    private function expect(CollectionRequest $request, array $allowed, string $action): void
    {
        if (! in_array($request->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => "A {$request->status->label()} request can't be {$action}."]);
        }
    }

    /**
     * @param  callable(CollectionRequest): void  $work
     * @param  callable(CollectionRequest): void  $notify
     */
    private function locked(CollectionRequest $request, callable $work, callable $notify): CollectionRequest
    {
        $locked = DB::transaction(function () use ($request, $work) {
            $locked = CollectionRequest::query()->lockForUpdate()->findOrFail($request->id);
            $work($locked);

            return $locked;
        });

        $locked->refresh();
        $notify($locked);

        return $locked;
    }

    private function unavailableReason(PickupTimeSlot $slot, Carbon $date, ?Address $address, int $booked): ?string
    {
        $config = config('ecocycle.collection');
        $tz = $config['timezone'];
        $day = Carbon::parse($date->toDateString(), $tz);

        if (in_array($day->toDateString(), $config['holidays'], true)) {
            return 'No collections on this date (holiday). Choose another date.';
        }
        if ($day->greaterThan($this->today()->addDays((int) $config['max_days_ahead']))) {
            return "Pickups can be booked up to {$config['max_days_ahead']} days ahead.";
        }
        if (! $slot->operatesOn($day)) {
            return "{$slot->name} is not offered on ".$day->format('l').'s.';
        }
        $opens = Carbon::parse($day->toDateString().' '.$config['operating_hours']['start'], $tz);
        $closes = Carbon::parse($day->toDateString().' '.$config['operating_hours']['end'], $tz);
        if ($slot->startsAt($day)->lessThan($opens) || $slot->endsAt($day)->greaterThan($closes)) {
            return 'This slot is outside collection operating hours.';
        }
        if ($slot->startsAt($day)->lessThan(Carbon::now($tz)->addHours((int) $config['min_lead_hours']))) {
            return "This slot has passed or starts within {$config['min_lead_hours']} hours. Choose a later one.";
        }
        if ($address && ! $slot->serves($address->district)) {
            return "{$slot->name} is not offered in {$address->district}.";
        }
        if ($booked >= $slot->capacity) {
            return 'This slot is fully booked. Choose another slot or date.';
        }

        return null;
    }
}
