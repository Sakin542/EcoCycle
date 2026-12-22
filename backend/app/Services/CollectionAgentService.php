<?php

namespace App\Services;

use App\Models\Collector;
use App\Models\CollectorVehicleAssignment;
use App\Models\Vehicle;
use Illuminate\Support\Facades\DB;

/** Collection agents and their vehicles. More operations arrive with the pickup API. */
class CollectionAgentService
{
    /**
     * Gives the collector this vehicle, closing their current assignment and any
     * other collector's open assignment of the same vehicle, so history stays exact.
     */
    public function assignVehicle(Collector $collector, Vehicle $vehicle, ?string $notes = null): CollectorVehicleAssignment
    {
        return DB::transaction(function () use ($collector, $vehicle, $notes) {
            $now = now();

            CollectorVehicleAssignment::query()
                ->whereNull('released_at')
                ->where(fn ($q) => $q->where('collector_id', $collector->id)->orWhere('vehicle_id', $vehicle->id))
                ->lockForUpdate()
                ->update(['released_at' => $now, 'updated_at' => $now]);

            return CollectorVehicleAssignment::create([
                'collector_id' => $collector->id,
                'vehicle_id' => $vehicle->id,
                'assigned_at' => $now,
                'notes' => $notes,
            ]);
        });
    }
}
