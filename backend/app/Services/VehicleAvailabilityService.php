<?php

namespace App\Services;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\CollectionStatus;
use App\Enums\MaintenanceStatus;
use App\Enums\VehicleStatus;
use App\Models\CleanupAssignment;
use App\Models\Collection as CollectionRun;
use App\Models\PickupTimeSlot;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The one place that decides whether a vehicle can be used at a time, and why not.
 * Pickup assignment, cleanup assignment, the vehicle list and the vehicle pages all ask
 * here, so every screen gives the same answer. Vehicle type and load are not checked
 * here: they depend on the job and stay in the pickup service.
 *
 * Blocks (reasons): archived, retired, in maintenance (status or a job in progress),
 * an expired registration or insurance (if ecocycle.vehicles.block_expired_documents),
 * another collector's pickup in the same slot, another cleanup job at the same time.
 * Warnings only: missing or soon-expiring documents, maintenance planned that day,
 * other work the same day when no slot was given.
 */
class VehicleAvailabilityService
{
    public function __construct(private readonly VehicleDocumentService $documents) {}

    /**
     * @param  array{ignore_run_id?: ?int, ignore_cleanup_id?: ?int, collector_id?: ?int, collector_user_id?: ?int, at?: ?CarbonInterface, check_documents?: bool}  $options
     *                                                                                                                                                                        `at` = a cleanup's start time (its window is cleanup_block_hours long).
     * @return array{available: bool, reasons: list<string>, warnings: list<string>, conflicts: list<array<string, mixed>>}
     */
    public function check(Vehicle $vehicle, CarbonInterface|string|null $date = null, ?PickupTimeSlot $slot = null, array $options = []): array
    {
        $tz = config('ecocycle.collection.timezone');
        $reasons = $warnings = $conflicts = [];

        // Status and archive state.
        if ($vehicle->trashed()) {
            $reasons[] = "{$vehicle->vehicle_code} is archived.";
        }
        if ($vehicle->current_status === VehicleStatus::Retired) {
            $reasons[] = "{$vehicle->vehicle_code} is retired.";
        }
        $inMaintenance = $vehicle->current_status === VehicleStatus::Maintenance
            || VehicleMaintenanceRecord::query()->where('vehicle_id', $vehicle->id)->where('status', MaintenanceStatus::InProgress->value)->exists();
        if ($inMaintenance) {
            $reasons[] = "{$vehicle->vehicle_code} is in maintenance.";
        }

        // Documents.
        if ($options['check_documents'] ?? true) {
            $docs = $this->documents->summary($vehicle);
            foreach ($this->documents->blocking($docs['items']) as $message) {
                $reasons[] = $message.'.';
            }
            foreach ($docs['items'] as $item) {
                if ($item['state'] === 'missing') {
                    $warnings[] = "No {$item['label']} on file.";
                } elseif ($item['state'] === 'expiring_soon') {
                    $warnings[] = "{$item['label']} expires on {$item['expires_on']}.";
                } elseif ($item['state'] === 'expired' && ! config('ecocycle.vehicles.block_expired_documents')) {
                    $warnings[] = "{$item['label']} expired on {$item['expires_on']}.";
                }
            }
        }

        // The time window to check against other work.
        $at = $options['at'] ?? null;
        $day = $at ? CarbonImmutable::instance($at)->setTimezone($tz) : ($date ? CarbonImmutable::parse(is_string($date) ? $date : $date->format('Y-m-d'), $tz) : null);
        if ($day) {
            [$from, $to] = $at
                ? [$day, $day->addHours((int) config('ecocycle.vehicles.cleanup_block_hours'))]
                : ($slot ? [CarbonImmutable::parse($day->toDateString().' '.$slot->start_time, $tz), CarbonImmutable::parse($day->toDateString().' '.$slot->end_time, $tz)] : [null, null]);
            $exact = $from !== null;

            $planned = VehicleMaintenanceRecord::query()->where('vehicle_id', $vehicle->id)
                ->where('status', MaintenanceStatus::Scheduled->value)->whereDate('scheduled_for', $day->toDateString())->first();
            if ($planned) {
                $warnings[] = "Maintenance is planned that day: {$planned->title}.";
            }

            foreach ($this->pickups($vehicle, $day, $options) as $run) {
                $slotOf = $run->timeSlot;
                $overlaps = ! $exact || ! $slotOf || $this->overlaps(
                    [CarbonImmutable::parse($day->toDateString().' '.$slotOf->start_time, $tz), CarbonImmutable::parse($day->toDateString().' '.$slotOf->end_time, $tz)], [$from, $to]);
                if (! $overlaps) {
                    continue;
                }
                $label = 'pickup '.($run->collectionRequest?->request_code ?? '#'.$run->id).($slotOf ? " ({$slotOf->window()})" : '');
                $conflicts[] = ['type' => 'pickup', 'id' => $run->collection_request_id, 'label' => $label];
                $exact ? $reasons[] = "{$vehicle->vehicle_code} is already out on {$label}." : $warnings[] = "Out on {$label} that day.";
            }

            foreach ($this->cleanups($vehicle, $day, $options) as $job) {
                $start = CarbonImmutable::instance($job->scheduled_at)->setTimezone($tz);
                $overlaps = ! $exact || $this->overlaps([$start, $start->addHours((int) config('ecocycle.vehicles.cleanup_block_hours'))], [$from, $to]);
                if (! $overlaps) {
                    continue;
                }
                $label = 'cleanup '.($job->report?->reference_number ?? '#'.$job->id).' at '.$start->format('H:i');
                $conflicts[] = ['type' => 'cleanup', 'id' => $job->id, 'label' => $label];
                $exact ? $reasons[] = "{$vehicle->vehicle_code} is already out on {$label}." : $warnings[] = "Out on {$label} that day.";
            }
        }

        return ['available' => $reasons === [], 'reasons' => array_values(array_unique($reasons)), 'warnings' => array_values(array_unique($warnings)), 'conflicts' => $conflicts];
    }

    /** The first reason, or null when the vehicle can be used. */
    public function reason(Vehicle $vehicle, CarbonInterface|string|null $date = null, ?PickupTimeSlot $slot = null, array $options = []): ?string
    {
        return $this->check($vehicle, $date, $slot, $options)['reasons'][0] ?? null;
    }

    /** @return Collection<int, CollectionRun> */
    private function pickups(Vehicle $vehicle, CarbonImmutable $day, array $options)
    {
        return CollectionRun::query()
            ->where('vehicle_id', $vehicle->id)
            ->whereDate('scheduled_date', $day->toDateString())
            ->whereIn('collection_status', CollectionStatus::activeValues())
            ->when($options['ignore_run_id'] ?? null, fn ($q, $id) => $q->whereKeyNot($id))
            // The same collector may take several pickups in one slot with one vehicle.
            ->when($options['collector_id'] ?? null, fn ($q, $id) => $q->where('collector_id', '!=', $id))
            ->with(['timeSlot', 'collectionRequest:id,request_code'])
            ->get();
    }

    /** @return Collection<int, CleanupAssignment> */
    private function cleanups(Vehicle $vehicle, CarbonImmutable $day, array $options)
    {
        $tz = config('ecocycle.collection.timezone');

        return CleanupAssignment::query()
            ->where('vehicle_id', $vehicle->id)
            ->whereIn('status', [CleanupAssignmentStatus::Assigned->value, CleanupAssignmentStatus::Scheduled->value, CleanupAssignmentStatus::InProgress->value])
            ->whereNotNull('scheduled_at')
            ->whereBetween('scheduled_at', [$day->startOfDay()->subHours((int) config('ecocycle.vehicles.cleanup_block_hours'))->utc(), $day->endOfDay()->utc()])
            ->when($options['ignore_cleanup_id'] ?? null, fn ($q, $id) => $q->whereKeyNot($id))
            ->when($options['collector_user_id'] ?? null, fn ($q, $id) => $q->where('collector_id', '!=', $id))
            ->with('report:id,reference_number')
            ->get()
            ->filter(fn ($job) => CarbonImmutable::instance($job->scheduled_at)->setTimezone($tz)->toDateString() === $day->toDateString()
                || CarbonImmutable::instance($job->scheduled_at)->setTimezone($tz)->addHours((int) config('ecocycle.vehicles.cleanup_block_hours'))->toDateString() === $day->toDateString());
    }

    /** @param array{0: CarbonImmutable, 1: CarbonImmutable} $a @param array{0: ?CarbonImmutable, 1: ?CarbonImmutable} $b */
    private function overlaps(array $a, array $b): bool
    {
        return $a[0]->lt($b[1]) && $b[0]->lt($a[1]);
    }
}
