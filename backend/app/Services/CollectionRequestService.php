<?php

namespace App\Services;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionRequestType;
use App\Enums\CollectionStatus;
use App\Models\Address;
use App\Models\CollectionRequest;
use App\Models\RecurringPickupSchedule;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use App\Models\WasteReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Residents' pickup requests (STEP 10): create, change, cancel and list; plus the shared
 * status history and resident notifications used by the other collection services.
 *
 * Every request books a time slot through CollectionSchedulingService::reserve() inside the
 * same transaction that saves it, so capacity is never exceeded.
 */
class CollectionRequestService
{
    public function __construct(private readonly WorkflowNotifier $notifier) {}

    // ---------------------------------------------------------------- queries

    /** @param array<string, mixed> $filters */
    public function paginate(array $filters, ?User $resident = null): LengthAwarePaginator
    {
        $query = CollectionRequest::query()
            ->with(['category', 'item', 'timeSlot', 'address', 'user', 'latestCollection.collector.user', 'latestCollection.vehicle'])
            ->when($resident, fn ($q) => $q->where('user_id', $resident->id));

        $this->applyFilters($query, $filters, staff: $resident === null);

        return $query->paginate((int) ($filters['per_page'] ?? config('ecocycle.pagination.default_per_page')));
    }

    public function loadDetail(CollectionRequest $request, bool $staff): CollectionRequest
    {
        return $request->load([
            'category', 'item', 'timeSlot', 'address', 'user', 'approver', 'wasteReport', 'recurringSchedule',
            'latestCollection' => fn ($q) => $q->with(['collector.user', 'vehicle', 'timeSlot', 'verifier']),
            'collections' => fn ($q) => $q->orderBy('id')->with([
                'collector.user', 'vehicle', 'timeSlot', 'trackingEvents', 'verifier',
                'assignments' => fn ($a) => $a->with(['collector.user', 'vehicle', 'assigner']),
            ]),
            'statusHistory.changedBy',
            'missedPickupReports.reviewer',
        ]);
    }

    // ------------------------------------------------------------- resident

    /**
     * @param  array<string, mixed>  $data  validated StoreCollectionRequest data
     */
    public function create(User $resident, array $data, CollectionSchedulingService $scheduling, ?RecurringPickupSchedule $schedule = null): CollectionRequest
    {
        [$address, $category, $item] = $this->resolveRefs($resident, $data);
        $date = Carbon::parse($data['requested_date'], config('ecocycle.collection.timezone'))->startOfDay();
        $report = $this->resolveReport($resident, $data);

        $request = DB::transaction(function () use ($resident, $data, $address, $category, $item, $date, $report, $schedule, $scheduling) {
            $slot = $scheduling->reserve((int) $data['pickup_time_slot_id'], $date, $address);

            $request = new CollectionRequest([
                'address_id' => $address->id,
                'requested_date' => $date->toDateString(),
                'notes' => $data['special_instructions'] ?? null,
                'request_type' => $data['request_type'],
                'waste_category_id' => $category->id,
                'waste_item_id' => $item?->id,
                'waste_description' => $data['waste_description'] ?? null,
                'estimated_quantity' => $data['estimated_quantity'] ?? null,
                'quantity_unit' => $data['quantity_unit'] ?? $category->unit?->value ?? 'kg',
            ]);
            $request->user()->associate($resident);
            $request->forceFill([
                'pickup_time_slot_id' => $slot->id,
                'recurring_pickup_schedule_id' => $schedule?->id,
                'waste_report_id' => $report?->id,
                // Recurring pickups were agreed once; each occurrence skips approval.
                'status' => $schedule ? CollectionRequestStatus::Approved : CollectionRequestStatus::Pending,
                'approved_at' => $schedule ? now() : null,
            ])->save();

            $this->record($request, $resident, 'status', null, CollectionRequestStatus::Pending,
                $schedule ? "Generated from recurring schedule #{$schedule->id}." : 'Requested by the resident.');
            if ($schedule) {
                $this->record($request, null, 'status', CollectionRequestStatus::Pending, CollectionRequestStatus::Approved, 'Recurring pickups are approved automatically.');
            }

            return $request;
        });

        if (! $schedule) {
            $this->notifyResident($request, 'collection_submitted', 'Pickup request received.',
                "thank you. We received your pickup request for {$scheduling->when($request)} and will confirm it soon.");
        }

        return $request->refresh();
    }

    /**
     * The resident may change the details, date or slot until a collector is assigned.
     *
     * @param  array<string, mixed>  $data  validated UpdateCollectionRequest data
     */
    public function update(CollectionRequest $request, User $resident, array $data, CollectionSchedulingService $scheduling): CollectionRequest
    {
        return DB::transaction(function () use ($request, $resident, $data, $scheduling) {
            $request = CollectionRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! $request->status->residentCanChange()) {
                abort(409, "A {$request->status->label()} request can no longer be changed. Contact us or cancel it.");
            }

            [$address, $category, $item] = $this->resolveRefs($resident, $data + [
                'address_id' => $request->address_id,
                'waste_category_id' => $request->waste_category_id,
                'waste_item_id' => array_key_exists('waste_item_id', $data) ? $data['waste_item_id'] : $request->waste_item_id,
            ]);

            $date = isset($data['requested_date']) ? Carbon::parse($data['requested_date'], config('ecocycle.collection.timezone')) : Carbon::parse($request->requested_date->toDateString(), config('ecocycle.collection.timezone'));
            $slotId = (int) ($data['pickup_time_slot_id'] ?? $request->pickup_time_slot_id);
            $moved = $slotId !== $request->pickup_time_slot_id || $date->toDateString() !== $request->requested_date->toDateString() || $address->id !== $request->address_id;
            $old = $scheduling->when($request);
            if ($moved) {
                $scheduling->reserve($slotId, $date, $address, $request->id);
            }

            $request->fill(array_filter([
                'address_id' => $address->id,
                'requested_date' => $date->toDateString(),
                'notes' => array_key_exists('special_instructions', $data) ? $data['special_instructions'] : $request->notes,
                'request_type' => $data['request_type'] ?? $request->request_type?->value,
                'waste_category_id' => $category->id,
                'waste_item_id' => $item?->id,
                'waste_description' => array_key_exists('waste_description', $data) ? $data['waste_description'] : $request->waste_description,
                'estimated_quantity' => array_key_exists('estimated_quantity', $data) ? $data['estimated_quantity'] : $request->estimated_quantity,
                'quantity_unit' => $data['quantity_unit'] ?? $request->quantity_unit,
            ], fn ($v) => $v !== '__unset__'));
            $request->forceFill(['pickup_time_slot_id' => $slotId])->save();

            if ($moved) {
                $request->unsetRelation('timeSlot');
                $this->record($request, $resident, 'rescheduled', $request->status, $request->status, "Changed by the resident: {$old} → {$scheduling->when($request)}.");
                // A confirmed schedule needs confirming again after the resident moves it.
                if ($request->status === CollectionRequestStatus::Scheduled) {
                    $this->transition($request, $resident, CollectionRequestStatus::Approved, 'The resident changed the date or slot.');
                }
            }

            return $request->refresh();
        });
    }

    /** Cancels a request (never deletes it). A live run is cancelled and its collector told. */
    public function cancel(CollectionRequest $request, User $resident, ?string $reason, CollectionAssignmentService $assignments): CollectionRequest
    {
        $after = null;
        $request = DB::transaction(function () use ($request, $resident, $reason, $assignments, &$after) {
            $request = CollectionRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! $request->status->residentCanCancel()) {
                abort(409, "A {$request->status->label()} request can't be cancelled.");
            }

            $after = $assignments->closeActiveRun($request, $resident, CollectionStatus::Cancelled, 'Cancelled by the resident.');
            $request->forceFill(['cancelled_at' => now(), 'cancellation_reason' => $reason ?: 'Cancelled by the resident.']);
            $this->transition($request, $resident, CollectionRequestStatus::Cancelled, $reason ?: 'Cancelled by the resident.');

            return $request;
        });
        $after?->__invoke();

        return $request->refresh();
    }

    // -------------------------------------------------------------- helpers

    /** Saves the new status and records it. Runs inside the caller's transaction. */
    public function transition(CollectionRequest $request, ?User $actor, CollectionRequestStatus $next, ?string $notes = null, ?int $collectionId = null): void
    {
        $old = $request->status;
        $request->forceFill(['status' => $next])->save();
        $this->record($request, $actor, 'status', $old, $next, $notes, $collectionId);
    }

    public function record(CollectionRequest $request, ?User $actor, string $event, CollectionRequestStatus|CollectionStatus|string|null $old, CollectionRequestStatus|CollectionStatus|string $new, ?string $notes = null, ?int $collectionId = null): void
    {
        $request->statusHistory()->create([
            'collection_id' => $collectionId,
            'changed_by' => $actor?->id,
            'event' => $event,
            'old_status' => $old instanceof \BackedEnum ? $old->value : $old,
            'new_status' => $new instanceof \BackedEnum ? $new->value : $new,
            'notes' => $notes ?: null,
        ]);
    }

    /**
     * @param  array<string, string>  $rows
     */
    public function notifyResident(CollectionRequest $request, string $event, string $headline, string $intro, ?string $reason = null, array $rows = [], ?string $dedupeKey = null, bool $email = true): void
    {
        $this->notifier->send($request->user()->first(), $request, $event, $headline, $intro,
            "/dashboard/collections/{$request->id}", $reason, $rows, ['collection_request_id' => $request->id], $email, $dedupeKey, 'View your pickup');
    }

    /** The resident's message for a status a staff member or collector set. */
    public function notifyStatus(CollectionRequest $request, ?string $notes = null): void
    {
        match ($request->status) {
            CollectionRequestStatus::Completed => $this->notifyResident($request, 'collection_completed', 'Collection completed.', 'your waste was collected. Thank you for recycling with EcoCycle.', $notes),
            CollectionRequestStatus::PartiallyCompleted => $this->notifyResident($request, 'collection_partial', 'Collection partly completed.', 'only part of your waste could be collected. See the note for what happens next.', $notes),
            CollectionRequestStatus::Missed => $this->notifyResident($request, 'pickup_missed', 'Pickup missed.', 'we could not collect your waste as planned. We will contact you to reschedule.', $notes),
            CollectionRequestStatus::Cancelled => $this->notifyResident($request, 'collection_cancelled', 'Pickup cancelled.', 'your pickup has been cancelled.', $notes),
            default => null,
        };
    }

    /**
     * The address must be the resident's own, not deleted; the category and item active.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Address, 1: WasteCategory, 2: ?WasteItem}
     */
    private function resolveRefs(User $resident, array $data): array
    {
        $address = Address::query()->where('user_id', $resident->id)->find($data['address_id'] ?? 0);
        if (! $address) {
            throw ValidationException::withMessages(['address_id' => 'Choose one of your saved addresses.']);
        }

        $category = WasteCategory::query()->active()->find($data['waste_category_id'] ?? 0);
        if (! $category) {
            throw ValidationException::withMessages(['waste_category_id' => 'Choose one of the active waste categories.']);
        }

        $item = null;
        if (! empty($data['waste_item_id'])) {
            $item = WasteItem::query()->active()->where('waste_category_id', $category->id)->find($data['waste_item_id']);
            if (! $item) {
                throw ValidationException::withMessages(['waste_item_id' => 'Choose an active item from the chosen category.']);
            }
        }

        return [$address, $category, $item];
    }

    /** Report-based cleanup collections must point at one of the resident's own reports. */
    private function resolveReport(User $resident, array $data): ?WasteReport
    {
        if (($data['request_type'] ?? null) !== CollectionRequestType::ReportCleanup->value) {
            return null;
        }
        $report = WasteReport::query()->where('user_id', $resident->id)->find($data['waste_report_id'] ?? 0);
        if (! $report) {
            throw ValidationException::withMessages(['waste_report_id' => 'Choose one of your own waste reports for a report-based cleanup.']);
        }

        return $report;
    }

    /** @param array<string, mixed> $filters */
    private function applyFilters(Builder $query, array $filters, bool $staff): void
    {
        if ($search = $filters['search'] ?? null) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function ($q) use ($like, $staff) {
                $q->where('request_code', 'like', $like)->orWhere('waste_description', 'like', $like);
                if ($staff) {
                    $q->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like));
                }
            });
        }
        if (! empty($filters['status'])) {
            $query->whereIn('status', (array) $filters['status']);
        }
        foreach (['request_type', 'waste_category_id', 'pickup_time_slot_id'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }
        if (! empty($filters['from'])) {
            $query->whereDate('requested_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('requested_date', '<=', $filters['to']);
        }
        if ($area = $filters['area'] ?? null) {
            $like = '%'.addcslashes($area, '%_\\').'%';
            $query->whereHas('address', fn ($a) => $a->withTrashed()->where(fn ($w) => $w->where('district', 'like', $like)->orWhere('upazila', 'like', $like)->orWhere('area', 'like', $like)));
        }
        if ($staff && ! empty($filters['collector_id'])) {
            $query->whereHas('collections', fn ($c) => $c->where('collector_id', $filters['collector_id'])->whereIn('collection_status', CollectionStatus::activeValues()));
        }
        if ($staff && ! empty($filters['proof'])) {
            // STEP 11: pickups whose proof photo is pending / verified / rejected.
            $query->whereHas('collections', fn ($c) => $c->where('verification_status', $filters['proof']));
        }
        if ($staff && ! empty($filters['vehicle_id'])) {
            $query->whereHas('collections', fn ($c) => $c->where('vehicle_id', $filters['vehicle_id'])->whereIn('collection_status', CollectionStatus::activeValues()));
        }

        $sort = $filters['sort'] ?? '-requested_date';
        $column = ltrim($sort, '-');
        $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('id', 'desc');
    }
}
