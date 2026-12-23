<?php

namespace App\Services;

use App\Enums\MaintenanceStatus;
use App\Enums\MaintenanceType;
use App\Enums\VehicleStatus;
use App\Exceptions\ApiException;
use App\Exceptions\ConfirmationRequiredException;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Maintenance jobs: scheduled -> in progress -> completed | cancelled.
 *
 * - Starting puts the vehicle in maintenance. If upcoming pickups or cleanups use it, staff
 *   see them and must confirm; nothing is reassigned silently.
 * - Only one job can be in progress per vehicle.
 * - Completing needs a cost (0 is fine) and returns the vehicle to in service (if a
 *   collector has it) or available.
 */
class VehicleMaintenanceService
{
    public function __construct(private readonly VehicleService $vehicles) {}

    /** @param array<string, mixed> $data */
    public function create(Vehicle $vehicle, User $actor, array $data): VehicleMaintenanceRecord
    {
        if ($vehicle->current_status === VehicleStatus::Retired || $vehicle->trashed()) {
            throw new ApiException("{$vehicle->vehicle_code} is retired or archived.", 409);
        }
        $record = new VehicleMaintenanceRecord;
        $record->fill($data);
        $record->type = MaintenanceType::from($data['type']);
        $record->vehicle_id = $vehicle->id;
        $record->status = MaintenanceStatus::Scheduled;
        $record->created_by = $actor->id;
        $record->save();

        return $record;
    }

    public function start(VehicleMaintenanceRecord $record, bool $confirm = false): VehicleMaintenanceRecord
    {
        return DB::transaction(function () use ($record, $confirm) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($record->vehicle_id);
            $record = VehicleMaintenanceRecord::query()->lockForUpdate()->findOrFail($record->id);
            if ($record->status !== MaintenanceStatus::Scheduled) {
                throw new ApiException('Only a scheduled maintenance job can be started.', 409);
            }
            if ($vehicle->current_status === VehicleStatus::Retired || $vehicle->trashed()) {
                throw new ApiException("{$vehicle->vehicle_code} is retired or archived.", 409);
            }
            if (VehicleMaintenanceRecord::query()->where('vehicle_id', $vehicle->id)->where('status', MaintenanceStatus::InProgress->value)->exists()) {
                throw new ApiException("{$vehicle->vehicle_code} already has a maintenance job in progress.", 409);
            }
            $work = $this->upcomingWork($vehicle);
            if ($work !== [] && ! $confirm) {
                throw new ConfirmationRequiredException(
                    "{$vehicle->vehicle_code} has ".count($work).' upcoming job(s). They keep this vehicle until you reassign them. Confirm to start maintenance anyway.',
                    ['upcoming_work' => $work],
                );
            }
            $record->forceFill(['status' => MaintenanceStatus::InProgress, 'started_at' => now()])->save();
            $vehicle->forceFill(['current_status' => VehicleStatus::Maintenance])->save();

            return $record;
        });
    }

    /** @param array<string, mixed> $data cost (required, >= 0), odometer_km, workshop, next_due_on, next_due_km, description */
    public function complete(VehicleMaintenanceRecord $record, array $data): VehicleMaintenanceRecord
    {
        return DB::transaction(function () use ($record, $data) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($record->vehicle_id);
            $record = VehicleMaintenanceRecord::query()->lockForUpdate()->findOrFail($record->id);
            if ($record->status !== MaintenanceStatus::InProgress) {
                throw new ApiException('Only a maintenance job in progress can be completed.', 409);
            }
            if (isset($data['odometer_km']) && $vehicle->odometer_km !== null && (float) $data['odometer_km'] < (float) $vehicle->odometer_km - 0.05) {
                throw ValidationException::withMessages(['odometer_km' => 'The odometer cannot be lower than the latest reading ('.(float) $vehicle->odometer_km.' km).']);
            }
            $record->fill(array_intersect_key($data, array_flip(['odometer_km', 'workshop', 'next_due_on', 'next_due_km', 'description'])));
            $record->forceFill(['status' => MaintenanceStatus::Completed, 'completed_at' => now(), 'cost' => $data['cost']])->save();
            $this->releaseVehicle($vehicle);

            return $record;
        });
    }

    public function cancel(VehicleMaintenanceRecord $record): VehicleMaintenanceRecord
    {
        return DB::transaction(function () use ($record) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($record->vehicle_id);
            $record = VehicleMaintenanceRecord::query()->lockForUpdate()->findOrFail($record->id);
            if (! in_array($record->status, [MaintenanceStatus::Scheduled, MaintenanceStatus::InProgress], true)) {
                throw new ApiException('This maintenance job is already finished.', 409);
            }
            $wasRunning = $record->status === MaintenanceStatus::InProgress;
            $record->forceFill(['status' => MaintenanceStatus::Cancelled, 'cancelled_at' => now()])->save();
            if ($wasRunning) {
                $this->releaseVehicle($vehicle);
            }

            return $record;
        });
    }

    /** Pickups and cleanups from today on that use the vehicle. @return list<array<string, mixed>> */
    public function upcomingWork(Vehicle $vehicle): array
    {
        $today = CarbonImmutable::now(config('ecocycle.collection.timezone'))->toDateString();

        return array_values(array_filter($this->vehicles->activeWork($vehicle), fn ($w) => $w['date'] === null || $w['date'] >= $today));
    }

    private function releaseVehicle(Vehicle $vehicle): void
    {
        if ($vehicle->current_status !== VehicleStatus::Maintenance) {
            return;
        }
        $vehicle->forceFill(['current_status' => $vehicle->currentAssignment()->exists() ? VehicleStatus::InService : VehicleStatus::Available])->save();
    }
}
