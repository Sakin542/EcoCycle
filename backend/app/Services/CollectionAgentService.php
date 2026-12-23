<?php

namespace App\Services;

use App\Enums\VehicleStatus;
use App\Enums\VerificationStatus;
use App\Exceptions\ApiException;
use App\Exceptions\ConfirmationRequiredException;
use App\Models\Collector;
use App\Models\CollectorVehicleAssignment;
use App\Models\Vehicle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Collection agents and their vehicles. One current collector per vehicle and one current
 * vehicle per collector; every hand-over and release is kept as history
 * (collector_vehicle_assignments, released_at NULL = current).
 */
class CollectionAgentService
{
    public function __construct(private readonly VehicleAvailabilityService $availability) {}

    /**
     * Gives the collector this vehicle, closing their current assignment and any
     * other collector's open assignment of the same vehicle, so history stays exact.
     * Low level: no checks. Staff use handOver(), which checks and locks.
     */
    public function assignVehicle(Collector $collector, Vehicle $vehicle, ?string $notes = null): CollectorVehicleAssignment
    {
        return DB::transaction(function () use ($collector, $vehicle, $notes) {
            $now = now();

            $previous = CollectorVehicleAssignment::query()
                ->whereNull('released_at')
                ->where(fn ($q) => $q->where('collector_id', $collector->id)->orWhere('vehicle_id', $vehicle->id))
                ->lockForUpdate()
                ->get();
            CollectorVehicleAssignment::query()->whereKey($previous->pluck('id'))->update(['released_at' => $now, 'updated_at' => $now]);

            // The collector's old vehicle is free again (unless in maintenance or retired).
            foreach ($previous->where('vehicle_id', '!=', $vehicle->id)->pluck('vehicle_id')->unique() as $oldId) {
                $this->markFree(Vehicle::withTrashed()->find($oldId));
            }
            if ($vehicle->current_status === VehicleStatus::Available) {
                $vehicle->forceFill(['current_status' => VehicleStatus::InService])->save();
            }

            return CollectorVehicleAssignment::create([
                'collector_id' => $collector->id,
                'vehicle_id' => $vehicle->id,
                'assigned_at' => $now,
                'notes' => $notes,
            ]);
        });
    }

    /**
     * Staff hand a vehicle to a collector. The vehicle and collector rows are locked, so two
     * staff members cannot hand out the same vehicle at once. If the vehicle (or the
     * collector) already has someone (something), staff must confirm the replacement.
     */
    public function handOver(Vehicle $vehicle, Collector $collector, ?string $notes = null, bool $confirm = false): CollectorVehicleAssignment
    {
        return DB::transaction(function () use ($vehicle, $collector, $notes, $confirm) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($vehicle->id);
            $collector = Collector::query()->lockForUpdate()->with('user')->findOrFail($collector->id);

            if ($collector->verification_status !== VerificationStatus::Verified || ! $collector->user?->isActive()) {
                throw ValidationException::withMessages(['collector_id' => 'Only a verified, active collector can receive a vehicle.']);
            }
            // Status, maintenance and documents (no date: other jobs do not matter for a hand-over).
            if ($reason = $this->availability->reason($vehicle)) {
                throw ValidationException::withMessages(['vehicle_id' => $reason]);
            }

            $current = CollectorVehicleAssignment::query()->whereNull('released_at')
                ->where(fn ($q) => $q->where('vehicle_id', $vehicle->id)->orWhere('collector_id', $collector->id))
                ->with(['collector.user', 'vehicle'])->get();
            if ($current->contains(fn ($a) => $a->vehicle_id === $vehicle->id && $a->collector_id === $collector->id)) {
                throw new ApiException("{$vehicle->vehicle_code} is already assigned to {$collector->user?->name}.", 409);
            }
            $vehicleHolder = $current->firstWhere('vehicle_id', $vehicle->id);
            $collectorsVehicle = $current->firstWhere('collector_id', $collector->id);
            if (($vehicleHolder || $collectorsVehicle) && ! $confirm) {
                $parts = array_filter([
                    $vehicleHolder ? "{$vehicle->vehicle_code} is with {$vehicleHolder->collector?->user?->name} since {$vehicleHolder->assigned_at->toDateString()}" : null,
                    $collectorsVehicle ? "{$collector->user?->name} currently drives {$collectorsVehicle->vehicle?->vehicle_code}" : null,
                ]);
                throw new ConfirmationRequiredException(implode('; ', $parts).'. Confirm to replace.', [
                    'current_collector' => $vehicleHolder ? ['id' => $vehicleHolder->collector_id, 'name' => $vehicleHolder->collector?->user?->name, 'since' => $vehicleHolder->assigned_at->toIso8601String()] : null,
                    'collector_current_vehicle' => $collectorsVehicle ? ['id' => $collectorsVehicle->vehicle_id, 'vehicle_code' => $collectorsVehicle->vehicle?->vehicle_code] : null,
                ]);
            }

            return $this->assignVehicle($collector, $vehicle, $notes);
        });
    }

    /** Ends the vehicle's current assignment. */
    public function release(Vehicle $vehicle, ?string $notes = null): CollectorVehicleAssignment
    {
        return DB::transaction(function () use ($vehicle, $notes) {
            $vehicle = Vehicle::withTrashed()->lockForUpdate()->findOrFail($vehicle->id);
            $current = CollectorVehicleAssignment::query()->whereNull('released_at')->where('vehicle_id', $vehicle->id)->lockForUpdate()->first();
            if (! $current) {
                throw new ApiException("{$vehicle->vehicle_code} is not assigned to anyone.", 409);
            }
            $current->forceFill([
                'released_at' => now(),
                'notes' => trim(($current->notes ? $current->notes.' · ' : '').($notes ? "Released: {$notes}" : 'Released')),
            ])->save();
            $this->markFree($vehicle);

            return $current;
        });
    }

    /** @return Collection<int, CollectorVehicleAssignment> */
    public function history(Vehicle $vehicle): Collection
    {
        return CollectorVehicleAssignment::query()->where('vehicle_id', $vehicle->id)
            ->with('collector.user')->orderByDesc('assigned_at')->orderByDesc('id')->get();
    }

    /** In service -> available when nobody drives it any more. */
    private function markFree(?Vehicle $vehicle): void
    {
        if ($vehicle && $vehicle->current_status === VehicleStatus::InService) {
            $vehicle->forceFill(['current_status' => VehicleStatus::Available])->save();
        }
    }
}
