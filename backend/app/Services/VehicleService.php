<?php

namespace App\Services;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\CollectionStatus;
use App\Enums\MaintenanceStatus;
use App\Enums\VehicleEnergyType;
use App\Enums\VehicleStatus;
use App\Exceptions\ApiException;
use App\Models\CleanupAssignment;
use App\Models\Collection as CollectionRun;
use App\Models\PickupTimeSlot;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Vehicle registration, details, status and archive (STEP 12).
 *
 * - Codes (VEH-0001) are generated when empty; codes, plates and chassis numbers are unique
 *   across archived vehicles too, compared after trimming and ignoring case.
 * - Archive = soft delete. Archive and retire are blocked while the vehicle has active
 *   pickups or cleanup jobs; the response lists them.
 * - current_status is never mass-assigned: maintenance and assignment set it.
 */
class VehicleService
{
    public function __construct(
        private readonly VehicleDocumentService $documents,
        private readonly VehicleAvailabilityService $availability,
        private readonly CollectionAssignmentService $pickups,
    ) {}

    /** @param array<string, mixed> $f */
    public function paginate(array $f): LengthAwarePaginator
    {
        $query = $this->filtered($f);
        $sort = $f['sort'] ?? 'vehicle_code';
        $dir = ($f['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $query->orderBy(in_array($sort, ['vehicle_code', 'registration_number', 'capacity', 'odometer_km', 'created_at'], true) ? $sort : 'vehicle_code', $dir);

        // Document state, maintenance due and availability are computed, so they filter in PHP.
        $computed = ! empty($f['document_state']) || ! empty($f['maintenance_due']) || ! empty($f['available_on']);
        if (! $computed) {
            $page = $query->paginate((int) ($f['per_page'] ?? 15));
            $page->getCollection()->each(fn (Vehicle $v) => $this->decorate($v, $f));

            return $page;
        }

        $all = $query->get()->each(fn (Vehicle $v) => $this->decorate($v, $f))->filter(function (Vehicle $v) use ($f) {
            if (! empty($f['document_state']) && $v->computed['document_summary']['overall'] !== $f['document_state']) {
                return false;
            }
            if (! empty($f['maintenance_due']) && ! in_array($v->computed['next_service']['state'] ?? null, ['due_soon', 'overdue'], true)) {
                return false;
            }

            return empty($f['available_on']) || $v->computed['availability']['available'];
        })->values();
        $perPage = (int) ($f['per_page'] ?? 15);
        $current = max(1, (int) ($f['page'] ?? 1));

        return new LengthAwarePaginator($all->forPage($current, $perPage)->values(), $all->count(), $perPage, $current, ['path' => request()->url()]);
    }

    /** Counts for the cards: total, available, in service, maintenance, expiring soon, expired. @return array<string, int> */
    public function summary(): array
    {
        $vehicles = Vehicle::query()->with('documents')->get();
        $docStates = $vehicles->map(fn (Vehicle $v) => $this->documents->summary($v)['overall']);

        return [
            'total' => $vehicles->count(),
            'available' => $vehicles->where('current_status', VehicleStatus::Available)->count(),
            'in_service' => $vehicles->where('current_status', VehicleStatus::InService)->count(),
            'maintenance' => $vehicles->where('current_status', VehicleStatus::Maintenance)->count(),
            'retired' => $vehicles->where('current_status', VehicleStatus::Retired)->count(),
            'archived' => Vehicle::onlyTrashed()->count(),
            'documents_expiring_soon' => $docStates->filter(fn ($s) => $s === 'expiring_soon')->count(),
            'documents_expired' => $docStates->filter(fn ($s) => $s === 'expired')->count(),
            'documents_missing' => $docStates->filter(fn ($s) => $s === 'missing')->count(),
        ];
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, ?UploadedFile $photo = null): Vehicle
    {
        $data = $this->normalise($data);
        $this->checkUnique($data);

        return DB::transaction(function () use ($data, $photo) {
            $vehicle = new Vehicle;
            $vehicle->fill($data);
            $vehicle->vehicle_code = $data['vehicle_code'] ?? $this->nextCode();
            $vehicle->current_status = VehicleStatus::Available;
            try {
                $vehicle->save();
            } catch (QueryException $e) {
                // Two staff members registering at once: the unique index decides; try the next code.
                if (empty($data['vehicle_code']) && str_contains($e->getMessage(), 'vehicle_code')) {
                    $vehicle->vehicle_code = $this->nextCode();
                    $vehicle->save();
                } else {
                    throw $e;
                }
            }
            if ($photo) {
                $vehicle->photo_path = $this->documents->storeFile($vehicle, $photo, 'photos')[0];
                $vehicle->save();
            }

            return $vehicle;
        });
    }

    /**
     * Updates details. Lowering capacity never blocks, but returns warnings for future
     * pickup slots that would be over the new limit.
     *
     * @param  array<string, mixed>  $data
     * @return array{vehicle: Vehicle, warnings: list<string>}
     */
    public function update(Vehicle $vehicle, array $data, ?UploadedFile $photo = null): array
    {
        $data = $this->normalise($data);
        $this->checkUnique($data, $vehicle->id);
        $warnings = isset($data['capacity']) && (float) $data['capacity'] < (float) $vehicle->capacity
            ? $this->overloadedSlots($vehicle, (float) $data['capacity'])
            : [];

        $vehicle->fill($data);
        if (! empty($data['vehicle_code'])) {
            $vehicle->vehicle_code = $data['vehicle_code'];
        }
        if ($photo) {
            $vehicle->photo_path = $this->documents->storeFile($vehicle, $photo, 'photos')[0];
        }
        $vehicle->save();

        return ['vehicle' => $vehicle, 'warnings' => $warnings];
    }

    /** Staff switch between available and in service. Maintenance and retired have their own actions. */
    public function changeStatus(Vehicle $vehicle, VehicleStatus $status): Vehicle
    {
        if (! in_array($status, [VehicleStatus::Available, VehicleStatus::InService], true)) {
            throw ValidationException::withMessages(['status' => 'Use the maintenance or retire actions for that status.']);
        }
        if ($vehicle->current_status === VehicleStatus::Retired) {
            throw new ApiException("{$vehicle->vehicle_code} is retired.", 409);
        }
        if ($vehicle->current_status === VehicleStatus::Maintenance || $vehicle->activeMaintenance()->exists()) {
            throw new ApiException("{$vehicle->vehicle_code} is in maintenance. Complete or cancel the maintenance job first.", 409);
        }
        $vehicle->forceFill(['current_status' => $status])->save();

        return $vehicle;
    }

    public function archive(Vehicle $vehicle): Vehicle
    {
        return DB::transaction(function () use ($vehicle) {
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicle->id);
            $this->assertNoActiveWork($vehicle, 'archive');
            $vehicle->currentAssignment()->first()?->forceFill(['released_at' => now(), 'notes' => 'Released: vehicle archived'])->save();
            $vehicle->delete();

            return $vehicle;
        });
    }

    public function restore(Vehicle $vehicle): Vehicle
    {
        $vehicle->restore();
        if ($vehicle->current_status === VehicleStatus::InService) {
            $vehicle->forceFill(['current_status' => VehicleStatus::Available])->save();
        }

        return $vehicle;
    }

    public function retire(Vehicle $vehicle, string $reason): Vehicle
    {
        return DB::transaction(function () use ($vehicle, $reason) {
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicle->id);
            if ($vehicle->current_status === VehicleStatus::Retired) {
                throw new ApiException("{$vehicle->vehicle_code} is already retired.", 409);
            }
            $this->assertNoActiveWork($vehicle, 'retire');
            if ($vehicle->activeMaintenance()->exists()) {
                throw new ApiException('Complete or cancel the maintenance in progress first.', 409);
            }
            $vehicle->currentAssignment()->first()?->forceFill(['released_at' => now(), 'notes' => 'Released: vehicle retired'])->save();
            $vehicle->forceFill(['current_status' => VehicleStatus::Retired, 'retired_at' => now(), 'retired_reason' => $reason])->save();

            return $vehicle;
        });
    }

    /**
     * Active pickups and cleanup jobs that use the vehicle (from today on, plus anything
     * still open from earlier).
     *
     * @return list<array{type: string, id: int, label: string, date: ?string}>
     */
    public function activeWork(Vehicle $vehicle): array
    {
        $runs = CollectionRun::query()->where('vehicle_id', $vehicle->id)
            ->whereIn('collection_status', CollectionStatus::activeValues())
            ->with(['collectionRequest:id,request_code', 'timeSlot'])->orderBy('scheduled_date')->get()
            ->map(fn ($r) => ['type' => 'pickup', 'id' => $r->collection_request_id, 'label' => 'Pickup '.($r->collectionRequest?->request_code ?? '#'.$r->id), 'date' => $r->scheduled_date?->toDateString()]);
        $jobs = CleanupAssignment::query()->where('vehicle_id', $vehicle->id)
            ->whereIn('status', [CleanupAssignmentStatus::Assigned->value, CleanupAssignmentStatus::Scheduled->value, CleanupAssignmentStatus::InProgress->value])
            ->with('report:id,reference_number')->orderBy('scheduled_at')->get()
            ->map(fn ($j) => ['type' => 'cleanup', 'id' => $j->id, 'label' => 'Cleanup '.($j->report?->reference_number ?? '#'.$j->id), 'date' => $j->scheduled_at?->toDateString()]);

        return $runs->concat($jobs)->values()->all();
    }

    /** Adds the computed parts used by lists and pages. @param array<string, mixed> $f */
    public function decorate(Vehicle $vehicle, array $f = []): Vehicle
    {
        $vehicle->loadMissing(['documents', 'currentAssignment.collector.user']);
        $vehicle->computed['document_summary'] = $this->documents->summary($vehicle);
        $vehicle->computed['next_service'] = $this->nextService($vehicle);
        if (! empty($f['available_on'])) {
            $slot = ! empty($f['pickup_time_slot_id']) ? PickupTimeSlot::find($f['pickup_time_slot_id']) : null;
            $vehicle->computed['availability'] = $this->availability->check($vehicle, $f['available_on'], $slot);
        }

        return $vehicle;
    }

    /**
     * Next service from the latest completed maintenance that set a due date or km:
     * due by date or by odometer, whichever comes first.
     *
     * @return array{state: string, due_on: ?string, due_km: ?float, days_left: ?int, km_left: ?float, by: ?string}
     */
    public function nextService(Vehicle $vehicle): array
    {
        $last = VehicleMaintenanceRecord::query()->where('vehicle_id', $vehicle->id)
            ->where('status', MaintenanceStatus::Completed->value)
            ->where(fn ($q) => $q->whereNotNull('next_due_on')->orWhereNotNull('next_due_km'))
            ->orderByDesc('completed_at')->first();
        if (! $last) {
            return ['state' => 'unknown', 'due_on' => null, 'due_km' => null, 'days_left' => null, 'km_left' => null, 'by' => null];
        }
        $today = CarbonImmutable::now(config('ecocycle.collection.timezone'))->startOfDay();
        $daysLeft = $last->next_due_on ? (int) $today->diffInDays(CarbonImmutable::parse($last->next_due_on->toDateString(), $today->getTimezone()), false) : null;
        $kmLeft = $last->next_due_km !== null && $vehicle->odometer_km !== null ? round((float) $last->next_due_km - (float) $vehicle->odometer_km, 1) : null;

        // Which limit comes first: compare days with km at ~50 km a day is guesswork, so
        // simply report overdue if either is past, due soon if either is close.
        $overdue = ($daysLeft !== null && $daysLeft < 0) || ($kmLeft !== null && $kmLeft < 0);
        $soon = ($daysLeft !== null && $daysLeft <= 14) || ($kmLeft !== null && $kmLeft <= 500);
        $by = $daysLeft !== null && ($kmLeft === null || ($daysLeft < 0) || ($kmLeft >= 0 && $daysLeft <= 14)) ? 'date' : ($kmLeft !== null ? 'km' : 'date');

        return [
            'state' => $overdue ? 'overdue' : ($soon ? 'due_soon' : 'ok'),
            'due_on' => $last->next_due_on?->toDateString(),
            'due_km' => $last->next_due_km === null ? null : (float) $last->next_due_km,
            'days_left' => $daysLeft,
            'km_left' => $kmLeft,
            'by' => $by,
        ];
    }

    public function photoUrl(Vehicle $vehicle): ?string
    {
        return $this->documents->link($vehicle->photo_path);
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<string, mixed> $f */
    private function filtered(array $f): Builder
    {
        return Vehicle::query()
            ->when(($f['archived'] ?? null) === 'only', fn ($q) => $q->onlyTrashed())
            ->when(($f['archived'] ?? null) === 'with', fn ($q) => $q->withTrashed())
            ->when($f['search'] ?? null, function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('vehicle_code', 'like', $like)->orWhere('registration_number', 'like', $like)
                    ->orWhere('brand', 'like', $like)->orWhere('model', 'like', $like)->orWhere('chassis_number', 'like', $like));
            })
            ->when($f['vehicle_type'] ?? null, fn ($q, $v) => $q->where('vehicle_type', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('current_status', $v))
            ->when($f['energy_type'] ?? null, fn ($q, $v) => $q->where('energy_type', $v))
            ->with(['documents', 'currentAssignment.collector.user']);
    }

    /** Trim, collapse spaces and upper-case codes and plates. @param array<string, mixed> $data @return array<string, mixed> */
    private function normalise(array $data): array
    {
        foreach (['vehicle_code', 'registration_number', 'chassis_number'] as $key) {
            if (array_key_exists($key, $data)) {
                $value = $data[$key] === null ? null : Str::upper(preg_replace('/\s+/', ' ', trim((string) $data[$key])));
                $data[$key] = $value === '' ? null : $value;
            }
        }
        if (isset($data['energy_type']) && $data['energy_type'] instanceof VehicleEnergyType) {
            $data['energy_type'] = $data['energy_type']->value;
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function checkUnique(array $data, ?int $ignoreId = null): void
    {
        $errors = [];
        foreach (['vehicle_code' => 'This vehicle code', 'registration_number' => 'This registration number', 'chassis_number' => 'This chassis number'] as $key => $label) {
            if (empty($data[$key])) {
                continue;
            }
            $taken = Vehicle::withTrashed()
                ->whereRaw("UPPER(REPLACE(TRIM({$key}), '  ', ' ')) = ?", [$data[$key]])
                ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
                ->first();
            if ($taken) {
                $errors[$key] = "{$label} is already used by {$taken->vehicle_code}".($taken->trashed() ? ' (archived)' : '').'.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function nextCode(): string
    {
        $max = Vehicle::withTrashed()->where('vehicle_code', 'like', 'VEH-%')->pluck('vehicle_code')
            ->map(fn ($c) => (int) preg_replace('/\D/', '', $c))->max() ?? 0;

        return 'VEH-'.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    private function assertNoActiveWork(Vehicle $vehicle, string $action): void
    {
        $work = $this->activeWork($vehicle);
        if ($work !== []) {
            $list = implode(', ', array_map(fn ($w) => $w['label'].($w['date'] ? " ({$w['date']})" : ''), array_slice($work, 0, 5)));
            throw ValidationException::withMessages(['vehicle' => "Can't {$action} {$vehicle->vehicle_code}: it still has active work: {$list}".(count($work) > 5 ? ' and more' : '').'. Reassign or finish them first.']);
        }
    }

    /** Future pickup slots whose planned load would exceed `$capacity`. @return list<string> */
    private function overloadedSlots(Vehicle $vehicle, float $capacity): array
    {
        $today = CarbonImmutable::now(config('ecocycle.collection.timezone'))->toDateString();

        return CollectionRun::query()->where('vehicle_id', $vehicle->id)
            ->whereIn('collection_status', CollectionStatus::activeValues())
            ->whereDate('scheduled_date', '>=', $today)
            ->with(['collectionRequest', 'timeSlot'])->get()
            ->groupBy(fn ($r) => $r->scheduled_date->toDateString().'|'.$r->pickup_time_slot_id)
            ->map(fn ($runs) => ['runs' => $runs, 'kg' => $runs->sum(fn ($r) => $this->pickups->estimatedKg($r->collectionRequest))])
            ->filter(fn ($g) => $g['kg'] > $capacity)
            ->map(fn ($g) => "{$g['runs']->first()->scheduled_date->toDateString()} {$g['runs']->first()->timeSlot?->window()}: about ".round($g['kg'])." kg planned, more than {$capacity} kg.")
            ->values()->all();
    }
}
