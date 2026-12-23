<?php

namespace App\Services;

use App\Enums\UsagePurpose;
use App\Enums\VehicleEnergyType;
use App\Exceptions\ApiException;
use App\Models\Collector;
use App\Models\CollectorVehicleAssignment;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleFuelLog;
use App\Models\VehicleUsageLog;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fuel logs and trips (usage logs), entered by people.
 *
 * Odometer rules: a reading may not be lower than any earlier reading or higher than any
 * later one (entries saved late are checked against their neighbours in time, not only
 * the latest value). vehicles.odometer_km is always the highest valid reading and is
 * recalculated when an entry is voided. Manual vehicles have no fuel logs and the odometer
 * is optional for them. total_cost = quantity x unit_price, calculated here.
 *
 * Collectors log only for the vehicle assigned to them at that time, and can correct their
 * own entry for ecocycle.vehicles.log_correction_hours; after that staff void it. Logs are
 * never deleted.
 */
class VehicleLogService
{
    public function __construct(private readonly VehicleDocumentService $files) {}

    // ------------------------------------------------------------------- fuel

    /** @param array<string, mixed> $data */
    public function addFuel(Vehicle $vehicle, User $actor, array $data, ?UploadedFile $receipt = null, ?Collector $collector = null): VehicleFuelLog
    {
        return DB::transaction(function () use ($vehicle, $actor, $data, $receipt, $collector) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($vehicle->id);
            $energy = $vehicle->energy_type ?? (isset($data['energy_type']) ? VehicleEnergyType::from($data['energy_type']) : null);
            if ($energy === VehicleEnergyType::Manual) {
                throw ValidationException::withMessages(['vehicle' => "{$vehicle->vehicle_code} is a manual vehicle: it has no fuel logs."]);
            }
            if (! $energy) {
                throw ValidationException::withMessages(['energy_type' => 'Choose what fuel this vehicle uses.']);
            }
            $at = $this->time($data['filled_at'] ?? now());
            $this->notInFuture($at, 'filled_at');
            if ($collector) {
                $this->assertAssigned($collector, $vehicle, $at);
            }
            $odometer = $data['odometer_km'] ?? null;
            if ($odometer === null) {
                throw ValidationException::withMessages(['odometer_km' => 'Enter the odometer reading.']);
            }
            $this->checkReading($vehicle, $at, (float) $odometer, 'odometer_km');

            $log = new VehicleFuelLog;
            $log->fill($data);
            $log->filled_at = $at;
            $log->forceFill([
                'vehicle_id' => $vehicle->id,
                'collector_id' => $collector?->id ?? $vehicle->currentAssignment()->value('collector_id'),
                'energy_type' => $energy,
                'unit' => $energy->unit(),
                'total_cost' => $this->total($data['quantity'], $data['unit_price']),
                'created_by' => $actor->id,
            ]);
            if ($receipt) {
                $log->receipt_path = $this->files->storeFile($vehicle, $receipt, 'receipts')[0];
            }
            $log->save();
            $this->refreshOdometer($vehicle);

            return $log;
        });
    }

    /** A collector corrects their own fuel log within the correction window. @param array<string, mixed> $data */
    public function correctFuel(VehicleFuelLog $log, User $actor, array $data): VehicleFuelLog
    {
        return DB::transaction(function () use ($log, $actor, $data) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($log->vehicle_id);
            $log = VehicleFuelLog::query()->lockForUpdate()->findOrFail($log->id);
            $this->assertCorrectable($log->created_by, $log->created_at, $log->voided_at, $actor);
            $at = isset($data['filled_at']) ? $this->time($data['filled_at']) : $log->filled_at;
            $this->notInFuture($at, 'filled_at');
            $odometer = array_key_exists('odometer_km', $data) ? $data['odometer_km'] : $log->odometer_km;
            if ($odometer !== null) {
                $this->checkReading($vehicle, $at, (float) $odometer, 'odometer_km', fuelId: $log->id);
            }
            $log->fill($data);
            $log->filled_at = $at;
            $log->total_cost = $this->total($log->quantity, $log->unit_price);
            $log->save();
            $this->refreshOdometer($vehicle);

            return $log;
        });
    }

    public function voidFuel(VehicleFuelLog $log, User $actor, string $reason): VehicleFuelLog
    {
        return DB::transaction(function () use ($log, $actor, $reason) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($log->vehicle_id);
            $log = VehicleFuelLog::query()->lockForUpdate()->findOrFail($log->id);
            if ($log->voided_at) {
                throw new ApiException('This entry is already voided.', 409);
            }
            $log->forceFill(['voided_at' => now(), 'voided_by' => $actor->id, 'void_reason' => $reason])->save();
            $this->refreshOdometer($vehicle);

            return $log;
        });
    }

    // ------------------------------------------------------------------ usage

    /**
     * Starts a trip (no ended_at), or records a finished one (with ended_at; staff).
     *
     * @param  array<string, mixed>  $data
     */
    public function startUsage(Vehicle $vehicle, User $actor, array $data, ?Collector $collector = null): VehicleUsageLog
    {
        return DB::transaction(function () use ($vehicle, $actor, $data, $collector) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($vehicle->id);
            $start = $this->time($data['started_at'] ?? now());
            $end = isset($data['ended_at']) ? $this->time($data['ended_at']) : null;
            $this->notInFuture($start, 'started_at');
            if ($end) {
                $this->notInFuture($end, 'ended_at');
                if ($end->lt($start)) {
                    throw ValidationException::withMessages(['ended_at' => 'The trip cannot end before it starts.']);
                }
            }
            if ($collector) {
                $this->assertAssigned($collector, $vehicle, $start);
            }
            if (! $end && VehicleUsageLog::query()->valid()->where('vehicle_id', $vehicle->id)->whereNull('ended_at')->exists()) {
                throw new ApiException("{$vehicle->vehicle_code} already has a trip in progress. End it first.", 409);
            }
            $startKm = $data['start_odometer_km'] ?? null;
            $endKm = $data['end_odometer_km'] ?? null;
            if (! $vehicle->isManual() && $startKm === null) {
                throw ValidationException::withMessages(['start_odometer_km' => 'Enter the odometer reading at the start.']);
            }
            if ($startKm !== null) {
                $this->checkReading($vehicle, $start, (float) $startKm, 'start_odometer_km');
            }
            if ($end) {
                $this->checkEnd($vehicle, $start, $startKm, $end, $endKm);
            }

            $log = new VehicleUsageLog;
            $log->fill(['started_at' => $start, 'ended_at' => $end, 'start_odometer_km' => $startKm, 'end_odometer_km' => $end ? $endKm : null,
                'purpose' => UsagePurpose::from($data['purpose'] ?? 'collection'), 'notes' => $data['notes'] ?? null]);
            $log->forceFill([
                'vehicle_id' => $vehicle->id,
                'collector_id' => $collector?->id ?? ($data['collector_id'] ?? $vehicle->currentAssignment()->value('collector_id')),
                'created_by' => $actor->id,
            ])->save();
            $this->refreshOdometer($vehicle);

            return $log;
        });
    }

    /** @param array<string, mixed> $data ended_at, end_odometer_km, notes */
    public function endUsage(VehicleUsageLog $log, User $actor, array $data, ?Collector $collector = null): VehicleUsageLog
    {
        return DB::transaction(function () use ($log, $data, $collector) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($log->vehicle_id);
            $log = VehicleUsageLog::query()->lockForUpdate()->findOrFail($log->id);
            if ($log->voided_at || $log->ended_at) {
                throw new ApiException('This trip is already finished or voided.', 409);
            }
            if ($collector && $log->collector_id !== $collector->id) {
                throw new ApiException('This trip is not yours.', 404);
            }
            $end = $this->time($data['ended_at'] ?? now());
            $this->notInFuture($end, 'ended_at');
            if ($end->lt($log->started_at)) {
                throw ValidationException::withMessages(['ended_at' => 'The trip cannot end before it starts.']);
            }
            $endKm = $data['end_odometer_km'] ?? null;
            $this->checkEnd($vehicle, $log->started_at, $log->start_odometer_km, $end, $endKm, $log->id);
            $log->forceFill(['ended_at' => $end, 'end_odometer_km' => $endKm, 'notes' => $data['notes'] ?? $log->notes])->save();
            $this->refreshOdometer($vehicle);

            return $log;
        });
    }

    /** A collector corrects their own trip within the correction window. @param array<string, mixed> $data */
    public function correctUsage(VehicleUsageLog $log, User $actor, array $data): VehicleUsageLog
    {
        return DB::transaction(function () use ($log, $actor, $data) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($log->vehicle_id);
            $log = VehicleUsageLog::query()->lockForUpdate()->findOrFail($log->id);
            $this->assertCorrectable($log->created_by, $log->created_at, $log->voided_at, $actor);
            $start = isset($data['started_at']) ? $this->time($data['started_at']) : $log->started_at;
            $startKm = array_key_exists('start_odometer_km', $data) ? $data['start_odometer_km'] : $log->start_odometer_km;
            $end = array_key_exists('ended_at', $data) ? ($data['ended_at'] ? $this->time($data['ended_at']) : null) : $log->ended_at;
            $endKm = array_key_exists('end_odometer_km', $data) ? $data['end_odometer_km'] : $log->end_odometer_km;
            if ($startKm !== null) {
                $this->checkReading($vehicle, $start, (float) $startKm, 'start_odometer_km', usageId: $log->id);
            }
            if ($end) {
                $this->checkEnd($vehicle, $start, $startKm, $end, $endKm, $log->id);
            }
            $log->fill(array_intersect_key($data, array_flip(['purpose', 'notes'])));
            $log->forceFill(['started_at' => $start, 'start_odometer_km' => $startKm, 'ended_at' => $end, 'end_odometer_km' => $end ? $endKm : null])->save();
            $this->refreshOdometer($vehicle);

            return $log;
        });
    }

    public function voidUsage(VehicleUsageLog $log, User $actor, string $reason): VehicleUsageLog
    {
        return DB::transaction(function () use ($log, $actor, $reason) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($log->vehicle_id);
            $log = VehicleUsageLog::query()->lockForUpdate()->findOrFail($log->id);
            if ($log->voided_at) {
                throw new ApiException('This entry is already voided.', 409);
            }
            $log->forceFill(['voided_at' => now(), 'voided_by' => $actor->id, 'void_reason' => $reason])->save();
            $this->refreshOdometer($vehicle);

            return $log;
        });
    }

    // --------------------------------------------------------------- odometer

    /**
     * Every valid odometer reading in time order: fuel fills, trip starts and trip ends.
     *
     * @return Collection<int, array{at: Carbon, km: float, source: string}>
     */
    public function readings(Vehicle $vehicle, ?int $fuelId = null, ?int $usageId = null): Collection
    {
        $fuel = VehicleFuelLog::query()->valid()->where('vehicle_id', $vehicle->id)->whereNotNull('odometer_km')
            ->when($fuelId, fn ($q) => $q->whereKeyNot($fuelId))->get(['id', 'filled_at', 'odometer_km'])
            ->map(fn ($l) => ['at' => $l->filled_at, 'km' => (float) $l->odometer_km, 'source' => 'fuel log of '.$l->filled_at->toDateTimeString()]);
        $usage = VehicleUsageLog::query()->valid()->where('vehicle_id', $vehicle->id)
            ->when($usageId, fn ($q) => $q->whereKeyNot($usageId))->get(['id', 'started_at', 'ended_at', 'start_odometer_km', 'end_odometer_km']);
        $trips = $usage->flatMap(fn ($l) => array_filter([
            $l->start_odometer_km !== null ? ['at' => $l->started_at, 'km' => (float) $l->start_odometer_km, 'source' => 'trip start of '.$l->started_at->toDateTimeString()] : null,
            $l->ended_at && $l->end_odometer_km !== null ? ['at' => $l->ended_at, 'km' => (float) $l->end_odometer_km, 'source' => 'trip end of '.$l->ended_at->toDateTimeString()] : null,
        ]));

        return $fuel->concat($trips)->sortBy(fn ($r) => $r['at']->getTimestamp())->values();
    }

    /** The reading must fit between its neighbours in time. */
    public function checkReading(Vehicle $vehicle, CarbonInterface $at, float $km, string $field, ?int $fuelId = null, ?int $usageId = null): void
    {
        if ($km < 0) {
            throw ValidationException::withMessages([$field => 'The odometer cannot be negative.']);
        }
        $readings = $this->readings($vehicle, $fuelId, $usageId);
        // Readings at exactly the same moment are not ordered against each other.
        $before = $readings->filter(fn ($r) => $r['at']->lt($at))->sortByDesc('km')->first();
        $after = $readings->filter(fn ($r) => $r['at']->gt($at))->sortBy('km')->first();
        if ($before && $km < $before['km']) {
            throw ValidationException::withMessages([$field => "The odometer cannot be lower than an earlier reading: {$before['km']} km ({$before['source']})."]);
        }
        if ($after && $km > $after['km']) {
            throw ValidationException::withMessages([$field => "The odometer cannot be higher than a later reading: {$after['km']} km ({$after['source']})."]);
        }
    }

    /** vehicles.odometer_km = the highest valid reading (null when there is none). */
    public function refreshOdometer(Vehicle $vehicle): void
    {
        $max = $this->readings($vehicle)->max('km');
        $vehicle->forceFill(['odometer_km' => $max])->save();
    }

    /**
     * Distance per unit between full-tank entries: for each full tank after the first, the
     * km since the previous full tank divided by the fuel bought after it (up to and
     * including this one). Only valid, odometer-bearing entries count.
     *
     * @return array<int, float> fuel log id => km per unit
     */
    public function efficiency(Vehicle $vehicle): array
    {
        $logs = VehicleFuelLog::query()->valid()->where('vehicle_id', $vehicle->id)->whereNotNull('odometer_km')->orderBy('filled_at')->orderBy('id')->get();
        $result = [];
        $lastFull = null;
        $since = 0.0;
        foreach ($logs as $log) {
            if ($lastFull) {
                $since += (float) $log->quantity;
            }
            if ($log->is_full_tank) {
                if ($lastFull && $since > 0) {
                    $result[$log->id] = round(((float) $log->odometer_km - (float) $lastFull->odometer_km) / $since, 2);
                }
                $lastFull = $log;
                $since = 0.0;
            }
        }

        return $result;
    }

    // ---------------------------------------------------------------- helpers

    private function total(mixed $quantity, mixed $unitPrice): string
    {
        // bcmath keeps money exact; fall back to rounded float maths without it.
        return function_exists('bcmul') ? bcadd(bcmul((string) $quantity, (string) $unitPrice, 4), '0', 2) : number_format(round((float) $quantity * (float) $unitPrice, 2), 2, '.', '');
    }

    private function notInFuture(CarbonInterface $at, string $field): void
    {
        if ($at->gt(now()->addMinutes(5))) {
            throw ValidationException::withMessages([$field => 'This time is in the future.']);
        }
    }

    private function checkEnd(Vehicle $vehicle, CarbonInterface $start, mixed $startKm, CarbonInterface $end, mixed $endKm, ?int $usageId = null): void
    {
        if (! $vehicle->isManual() && $endKm === null) {
            throw ValidationException::withMessages(['end_odometer_km' => 'Enter the odometer reading at the end.']);
        }
        if ($endKm === null) {
            return;
        }
        if ($startKm !== null && (float) $endKm < (float) $startKm) {
            throw ValidationException::withMessages(['end_odometer_km' => 'The end reading cannot be lower than the start reading.']);
        }
        $this->checkReading($vehicle, $end, (float) $endKm, 'end_odometer_km', usageId: $usageId);
    }

    /** The collector must have had this vehicle at that moment. */
    private function assertAssigned(Collector $collector, Vehicle $vehicle, CarbonInterface $at): void
    {
        $had = CollectorVehicleAssignment::query()->where('collector_id', $collector->id)->where('vehicle_id', $vehicle->id)
            ->where('assigned_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('released_at')->orWhere('released_at', '>', $at))
            ->exists();
        if (! $had) {
            throw new ApiException('You can only log for the vehicle assigned to you at that time.', 403);
        }
    }

    private function assertCorrectable(?int $createdBy, ?CarbonInterface $createdAt, ?CarbonInterface $voidedAt, User $actor): void
    {
        if ($createdBy !== $actor->id) {
            throw new ApiException('You can only correct your own entries.', 404);
        }
        if ($voidedAt) {
            throw new ApiException('This entry was voided.', 409);
        }
        if ($createdAt && $createdAt->lt(now()->subHours((int) config('ecocycle.vehicles.log_correction_hours')))) {
            throw new ApiException('Entries can be corrected for '.config('ecocycle.vehicles.log_correction_hours').' hours. Ask a staff member to void it.', 409);
        }
    }

    /** Input times may carry any offset; store them in the app timezone (UTC). */
    private function time(mixed $value): Carbon
    {
        return Carbon::parse($value)->setTimezone(config('app.timezone'));
    }
}
