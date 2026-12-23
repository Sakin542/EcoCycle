<?php

namespace App\Services;

use App\Enums\RecurrenceType;
use App\Enums\RecurringGenerationStatus;
use App\Enums\RecurringScheduleStatus;
use App\Models\Address;
use App\Models\PickupTimeSlot;
use App\Models\RecurringPickupGeneration;
use App\Models\RecurringPickupSchedule;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recurring pickups (STEP 10): residents' repeating schedules, and the daily generation of
 * the collection requests they produce.
 *
 * Generation is idempotent: each occurrence first claims a row in
 * recurring_pickup_generations, unique per schedule and date, so running the command
 * twice (or two workers at once) can never create the same request twice. Paused,
 * cancelled and ended schedules generate nothing; end dates and holidays are respected;
 * a full or closed slot is handled per `recurring_pickups.on_unavailable`; every skip and
 * failure is recorded with its reason for staff to review.
 */
class RecurringPickupService
{
    /** Fields a resident sets. */
    private const FIELDS = [
        'address_id', 'waste_category_id', 'waste_item_id', 'request_type', 'estimated_quantity', 'quantity_unit', 'notes',
        'recurrence_type', 'recurrence_interval', 'preferred_weekday', 'preferred_day_of_month', 'preferred_time_slot_id', 'start_date', 'end_date',
    ];

    public function __construct(
        private readonly CollectionRequestService $requests,
        private readonly CollectionSchedulingService $scheduling,
        private readonly WorkflowNotifier $notifier,
    ) {}

    // ------------------------------------------------------------- resident

    /** @param array<string, mixed> $data validated StoreRecurringPickupRequest data */
    public function create(User $resident, array $data): RecurringPickupSchedule
    {
        $this->checkRefs($resident, $data);
        $schedule = new RecurringPickupSchedule($this->attributes($data));
        $schedule->user()->associate($resident);
        $schedule->forceFill(['status' => RecurringScheduleStatus::Active]);
        $schedule->forceFill(['next_scheduled_at' => $this->nextOccurrence($schedule, $this->scheduling->today())?->toDateString()])->save();

        return $schedule->refresh();
    }

    /** @param array<string, mixed> $data */
    public function update(RecurringPickupSchedule $schedule, User $resident, array $data): RecurringPickupSchedule
    {
        $this->ensureNot($schedule, [RecurringScheduleStatus::Cancelled, RecurringScheduleStatus::Ended], 'changed');
        $this->checkRefs($resident, array_merge($schedule->only(self::FIELDS), $data));

        $schedule->fill($this->attributes($data));
        $schedule->forceFill(['next_scheduled_at' => $this->nextOccurrence($schedule, $this->scheduling->today())?->toDateString()])->save();

        return $schedule->refresh();
    }

    public function pause(RecurringPickupSchedule $schedule): RecurringPickupSchedule
    {
        $this->ensureNot($schedule, [RecurringScheduleStatus::Paused, RecurringScheduleStatus::Cancelled, RecurringScheduleStatus::Ended], 'paused');
        $schedule->forceFill(['status' => RecurringScheduleStatus::Paused, 'paused_at' => now()])->save();

        return $schedule->refresh();
    }

    /** Resumes from today: occurrences that fell while paused are not created afterwards. */
    public function resume(RecurringPickupSchedule $schedule): RecurringPickupSchedule
    {
        if ($schedule->status !== RecurringScheduleStatus::Paused) {
            throw ValidationException::withMessages(['status' => 'Only a paused schedule can be resumed.']);
        }
        $next = $this->nextOccurrence($schedule, $this->scheduling->today());
        $schedule->forceFill([
            'status' => $next ? RecurringScheduleStatus::Active : RecurringScheduleStatus::Ended,
            'paused_at' => null,
            'next_scheduled_at' => $next?->toDateString(),
        ])->save();

        return $schedule->refresh();
    }

    /** Stops the schedule for good. Requests already generated are kept. */
    public function cancel(RecurringPickupSchedule $schedule): RecurringPickupSchedule
    {
        $this->ensureNot($schedule, [RecurringScheduleStatus::Cancelled], 'cancelled');
        $schedule->forceFill(['status' => RecurringScheduleStatus::Cancelled, 'cancelled_at' => now(), 'next_scheduled_at' => null])->save();

        return $schedule->refresh();
    }

    // ------------------------------------------------------------- generation

    /** Active schedules with an occurrence inside the generation window from $today. @return Collection<int, int> ids */
    public function dueScheduleIds(Carbon $today): Collection
    {
        $horizon = $today->copy()->addDays((int) config('ecocycle.recurring_pickups.generate_days_ahead'));

        return RecurringPickupSchedule::query()->active()
            ->whereNotNull('next_scheduled_at')
            ->whereDate('next_scheduled_at', '<=', $horizon->toDateString())
            ->orderBy('id')
            ->pluck('id');
    }

    /**
     * Generates every occurrence of one schedule from today to the horizon, then moves
     * next_scheduled_at on. Safe to run any number of times.
     *
     * @return list<RecurringPickupGeneration>
     */
    public function generateFor(int $scheduleId, Carbon $today): array
    {
        $results = [];
        $horizon = $today->copy()->addDays((int) config('ecocycle.recurring_pickups.generate_days_ahead'));

        // Bounded loop: a daily schedule produces at most horizon + 1 occurrences per run.
        for ($guard = 0; $guard < 400; $guard++) {
            $schedule = RecurringPickupSchedule::query()->with(['user', 'address', 'timeSlot'])->find($scheduleId);
            if (! $schedule || $schedule->status !== RecurringScheduleStatus::Active || ! $schedule->next_scheduled_at) {
                break;
            }
            $date = Carbon::parse($schedule->next_scheduled_at->toDateString(), config('ecocycle.collection.timezone'));
            if ($date->greaterThan($horizon)) {
                break;
            }

            // Occurrences already in the past (the job did not run) are recorded as skipped, not booked late.
            $results[] = $date->lessThan($today)
                ? $this->claim($schedule, $date, RecurringGenerationStatus::Skipped, 'The date passed before the request could be generated.')
                : $this->generateOccurrence($schedule, $date);

            $this->advance($schedule, $date);
        }

        return array_values(array_filter($results));
    }

    /** Next occurrence on or after $from, respecting the start and end dates; null once past the end. */
    public function nextOccurrence(RecurringPickupSchedule $schedule, Carbon $from): ?Carbon
    {
        $tz = config('ecocycle.collection.timezone');
        $start = Carbon::parse($schedule->start_date->toDateString(), $tz);
        $from = Carbon::parse($from->toDateString(), $tz)->max($start);
        $interval = max(1, (int) $schedule->recurrence_interval);

        $next = match ($schedule->recurrence_type) {
            // Daily repeats every `interval` days (1 = every day); custom is the same with any interval.
            RecurrenceType::Daily, RecurrenceType::Custom => $this->stepDays($start, $from, $interval),
            RecurrenceType::Weekly, RecurrenceType::Biweekly => $this->stepWeeks($start, $from, $schedule->preferred_weekday ?? $start->isoWeekday(),
                ($schedule->recurrence_type === RecurrenceType::Biweekly ? 2 : 1) * $interval),
            RecurrenceType::Monthly => $this->stepMonths($start, $from, $schedule->preferred_day_of_month ?? min(28, $start->day), $interval),
        };

        if ($schedule->end_date && $next->greaterThan(Carbon::parse($schedule->end_date->toDateString(), $tz))) {
            return null;
        }

        return $next;
    }

    // -------------------------------------------------------------- helpers

    private function generateOccurrence(RecurringPickupSchedule $schedule, Carbon $date): ?RecurringPickupGeneration
    {
        if (in_array($date->toDateString(), config('ecocycle.collection.holidays'), true)) {
            return $this->claim($schedule, $date, RecurringGenerationStatus::Skipped, 'Holiday: no collections on this date.');
        }

        $slots = collect([$schedule->preferred_time_slot_id]);
        if (config('ecocycle.recurring_pickups.on_unavailable') === 'next_slot') {
            $slots = $slots->merge(PickupTimeSlot::query()->active()->whereKeyNot($schedule->preferred_time_slot_id)->orderBy('sort_order')->pluck('id'));
        }

        try {
            return DB::transaction(function () use ($schedule, $date, $slots) {
                // Claim the occurrence first: a second run stops here.
                $generation = RecurringPickupGeneration::create([
                    'recurring_pickup_schedule_id' => $schedule->id,
                    'scheduled_for' => $date->toDateString(),
                    'generation_status' => RecurringGenerationStatus::Failed,
                    'error_message' => 'In progress.',
                ]);

                $lastError = null;
                foreach ($slots as $slotId) {
                    try {
                        $request = DB::transaction(fn () => $this->requests->create($schedule->user, [
                            'address_id' => $schedule->address_id,
                            'waste_category_id' => $schedule->waste_category_id,
                            'waste_item_id' => $schedule->waste_item_id,
                            'request_type' => $schedule->request_type->value,
                            'estimated_quantity' => $schedule->estimated_quantity,
                            'quantity_unit' => $schedule->quantity_unit,
                            'special_instructions' => $schedule->notes,
                            'requested_date' => $date->toDateString(),
                            'pickup_time_slot_id' => $slotId,
                        ], $this->scheduling, $schedule));

                        $generation->forceFill([
                            'collection_request_id' => $request->id,
                            'generation_status' => RecurringGenerationStatus::Generated,
                            'error_message' => $slotId !== $schedule->preferred_time_slot_id ? 'Preferred slot unavailable; booked another slot that day.' : null,
                        ])->save();

                        DB::afterCommit(fn () => $this->notifier->send($schedule->user, $request, 'recurring_pickup_upcoming', 'Your recurring pickup is coming up.',
                            "your regular pickup is booked for {$this->scheduling->when($request)}. Please have your waste ready.",
                            "/dashboard/collections/{$request->id}", data: ['collection_request_id' => $request->id], actionText: 'View your pickup'));

                        return $generation;
                    } catch (ValidationException $e) {
                        $lastError = collect($e->errors())->flatten()->first();
                    }
                }

                $generation->forceFill([
                    'generation_status' => RecurringGenerationStatus::Skipped,
                    'error_message' => 'No slot available: '.($lastError ?? 'unknown reason').'.',
                ])->save();

                return $generation;
            });
        } catch (UniqueConstraintViolationException) {
            return null; // already generated
        } catch (\Throwable $e) {
            report($e);

            return $this->claim($schedule, $date, RecurringGenerationStatus::Failed, mb_substr($e->getMessage(), 0, 500));
        }
    }

    /** Records an occurrence without a request; null when it was already recorded. */
    private function claim(RecurringPickupSchedule $schedule, Carbon $date, RecurringGenerationStatus $status, string $message): ?RecurringPickupGeneration
    {
        try {
            return RecurringPickupGeneration::create([
                'recurring_pickup_schedule_id' => $schedule->id,
                'scheduled_for' => $date->toDateString(),
                'generation_status' => $status,
                'error_message' => $message,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function advance(RecurringPickupSchedule $schedule, Carbon $date): void
    {
        $next = $this->nextOccurrence($schedule, $date->copy()->addDay());
        $schedule->forceFill([
            'next_scheduled_at' => $next?->toDateString(),
            'status' => $next ? $schedule->status : RecurringScheduleStatus::Ended,
        ])->save();
    }

    private function stepDays(Carbon $start, Carbon $from, int $every): Carbon
    {
        $diff = (int) $start->diffInDays($from);

        return $start->copy()->addDays((int) (ceil($diff / $every) * $every));
    }

    private function stepWeeks(Carbon $start, Carbon $from, int $weekday, int $everyWeeks): Carbon
    {
        $anchor = $start->copy();
        while ($anchor->isoWeekday() !== $weekday) {
            $anchor->addDay();
        }
        if ($from->lessThanOrEqualTo($anchor)) {
            return $anchor;
        }
        $period = 7 * $everyWeeks;
        $diff = (int) $anchor->diffInDays($from);

        return $anchor->addDays((int) (ceil($diff / $period) * $period));
    }

    private function stepMonths(Carbon $start, Carbon $from, int $day, int $everyMonths): Carbon
    {
        $candidate = $start->copy()->startOfMonth()->setDay(min($day, 28));
        if ($candidate->lessThan($start)) {
            $candidate->addMonthsNoOverflow($everyMonths);
        }
        while ($candidate->lessThan($from)) {
            $candidate->addMonthsNoOverflow($everyMonths);
        }

        return $candidate;
    }

    /** @param array<string, mixed> $data */
    private function checkRefs(User $resident, array $data): void
    {
        if (isset($data['address_id']) && ! Address::query()->where('user_id', $resident->id)->whereKey($data['address_id'])->exists()) {
            throw ValidationException::withMessages(['address_id' => 'Choose one of your saved addresses.']);
        }
        if (isset($data['waste_category_id']) && ! WasteCategory::query()->active()->whereKey($data['waste_category_id'])->exists()) {
            throw ValidationException::withMessages(['waste_category_id' => 'Choose one of the active waste categories.']);
        }
        if (! empty($data['waste_item_id']) && ! WasteItem::query()->active()->where('waste_category_id', $data['waste_category_id'] ?? 0)->whereKey($data['waste_item_id'])->exists()) {
            throw ValidationException::withMessages(['waste_item_id' => 'Choose an active item from the chosen category.']);
        }
        if (isset($data['preferred_time_slot_id']) && ! PickupTimeSlot::query()->active()->whereKey($data['preferred_time_slot_id'])->exists()) {
            throw ValidationException::withMessages(['preferred_time_slot_id' => 'Choose an active time slot.']);
        }
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function attributes(array $data): array
    {
        return array_intersect_key($data, array_flip(self::FIELDS));
    }

    /** @param list<RecurringScheduleStatus> $not */
    private function ensureNot(RecurringPickupSchedule $schedule, array $not, string $action): void
    {
        if (in_array($schedule->status, $not, true)) {
            throw ValidationException::withMessages(['status' => "A {$schedule->status->label()} schedule can't be {$action}."]);
        }
    }
}
