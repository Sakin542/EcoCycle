<?php

namespace App\Services;

use App\Events\VehicleChanged;
use App\Models\CollectorVehicleAssignment;
use Illuminate\Support\Facades\DB;

/**
 * Collects vehicle changes made during a request and pushes one `vehicle.changed` per
 * vehicle after the transaction commits (never for rolled-back changes). A down WebSocket
 * server never breaks the request (rescue). Model events call `touched()`.
 */
class VehicleBroadcaster
{
    /** @var array<int, array{parts: array<string, true>, users: array<int, true>}> */
    private array $pending = [];

    private bool $scheduled = false;

    public function touched(int $vehicleId, string $part, ?int $collectorUserId = null): void
    {
        $this->pending[$vehicleId]['parts'][$part] = true;
        $this->pending[$vehicleId]['users'] ??= [];
        if ($collectorUserId) {
            $this->pending[$vehicleId]['users'][$collectorUserId] = true;
        }
        if (! $this->scheduled) {
            $this->scheduled = true;
            DB::afterCommit(fn () => $this->flush());
        }
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        $this->scheduled = false;
        foreach ($pending as $vehicleId => $info) {
            $users = array_keys($info['users']);
            // Whoever drives it now also hears about it.
            $current = CollectorVehicleAssignment::query()->where('vehicle_id', $vehicleId)->whereNull('released_at')
                ->join('collectors', 'collectors.id', '=', 'collector_vehicle_assignments.collector_id')->value('collectors.user_id');
            if ($current) {
                $users[] = (int) $current;
            }
            rescue(fn () => broadcast(new VehicleChanged($vehicleId, array_keys($info['parts']), array_values(array_unique($users)))));
        }
    }
}
