<?php

namespace App\Services;

use App\Enums\MaintenanceStatus;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleFuelLog;
use App\Models\VehicleMaintenanceRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Cost per km (STEP 12). All amounts in BDT; dates in the collection timezone.
 *
 * Distance = last valid odometer reading in the period - the reading at the start of the
 *   period (the latest reading before it, or the first one inside it when there is none).
 *   Readings come from fuel logs and trip logs together, so no distance counts twice.
 * Running cost = fuel + completed maintenance in the period.
 * Document cost = each document's cost spread evenly by day over its valid dates; only the
 *   days inside the period count.
 * Running cost / km and total cost / km = (running + documents) / distance.
 * Fleet cost / km = sum of costs / sum of distance, over vehicles with a valid distance
 *   (not an average of vehicle results).
 * No distance or 0 => "Not enough data" with the reason; never 0 or infinity.
 * Voided logs, cancelled or unfinished maintenance and archived documents are ignored.
 */
class VehicleCostReportService
{
    public function __construct(private readonly VehicleLogService $logs) {}

    /** @param array<string, mixed> $f from, to (Y-m-d), vehicle_id, vehicle_type, energy_type @return array<string, mixed> */
    public function report(array $f): array
    {
        [$from, $to] = $this->period($f);
        $vehicles = $this->vehicles($f);
        $days = (int) round($from->startOfDay()->diffInDays($to->startOfDay())) + 1;
        [$prevFrom, $prevTo] = [$from->subDays($days), $from->subDay()->endOfDay()];

        $rows = $vehicles->map(function (Vehicle $v) use ($from, $to, $prevFrom, $prevTo) {
            $now = $this->vehiclePeriod($v, $from, $to);
            $prev = $this->vehiclePeriod($v, $prevFrom, $prevTo);
            $now['vehicle'] = ['id' => $v->id, 'vehicle_code' => $v->vehicle_code, 'registration_number' => $v->registration_number,
                'vehicle_type' => $v->vehicle_type?->value, 'energy_type' => $v->energy_type?->value, 'archived' => $v->trashed()];
            $now['previous_total_cost_per_km'] = $prev['total_cost_per_km'];
            $now['change_percent'] = $now['total_cost_per_km'] !== null && $prev['total_cost_per_km']
                ? round(($now['total_cost_per_km'] - $prev['total_cost_per_km']) / $prev['total_cost_per_km'] * 100, 1)
                : null;

            return $now;
        })->values();

        $prevFleet = $this->fleet($vehicles->map(fn ($v) => $this->vehiclePeriod($v, $prevFrom, $prevTo))->values());

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days, 'timezone' => $from->getTimezone()->getName()],
            'previous_period' => ['from' => $prevFrom->toDateString(), 'to' => $prevTo->toDateString()],
            'currency' => 'BDT',
            'fleet' => $this->fleet($rows) + ['previous_total_cost_per_km' => $prevFleet['total_cost_per_km']],
            'vehicles' => $rows,
            'monthly' => $this->monthly($vehicles, $to),
        ];
    }

    /** Rows for the CSV, protected against formula injection. @param array<string, mixed> $report @return list<list<string>> */
    public function csvRows(array $report): array
    {
        $rows = [['Vehicle', 'Plate', 'Type', 'Energy', 'Distance km', 'Fuel BDT', 'Maintenance BDT', 'Documents BDT', 'Running cost BDT', 'Total cost BDT',
            'Running cost per km', 'Total cost per km', 'km per unit', 'Change vs previous %', 'Note']];
        foreach ($report['vehicles'] as $r) {
            $rows[] = [$r['vehicle']['vehicle_code'], $r['vehicle']['registration_number'], $r['vehicle']['vehicle_type'], $r['vehicle']['energy_type'],
                $r['distance_km'], $r['fuel_cost'], $r['maintenance_cost'], $r['document_cost'], $r['running_cost'], $r['total_cost'],
                $r['running_cost_per_km'], $r['total_cost_per_km'], $r['km_per_unit'], $r['change_percent'], $r['reason']];
        }
        $fleet = $report['fleet'];
        $rows[] = ['Fleet', '', '', '', $fleet['distance_km'], $fleet['fuel_cost'], $fleet['maintenance_cost'], $fleet['document_cost'], $fleet['running_cost'], $fleet['total_cost'],
            $fleet['running_cost_per_km'], $fleet['total_cost_per_km'], '', '', $fleet['reason']];

        return array_map(fn ($row) => array_map(fn ($cell) => $this->safeCell($cell), $row), $rows);
    }

    /** Text that starts like a formula is prefixed with ' so spreadsheets show it as text. */
    public function safeCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    // ---------------------------------------------------------------- pieces

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public function period(array $f): array
    {
        $tz = config('ecocycle.collection.timezone');
        $now = CarbonImmutable::now($tz);
        $from = ! empty($f['from']) ? CarbonImmutable::parse($f['from'], $tz)->startOfDay() : $now->startOfMonth();
        $to = ! empty($f['to']) ? CarbonImmutable::parse($f['to'], $tz)->endOfDay() : $now->endOfMonth();

        return [$from, $to];
    }

    /** @return array<string, mixed> */
    public function vehiclePeriod(Vehicle $v, CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$distance, $reason] = $this->distance($v, $from, $to);
        $fuel = VehicleFuelLog::query()->valid()->where('vehicle_id', $v->id)->whereBetween('filled_at', [$from->utc(), $to->utc()]);
        $fuelCost = round((float) (clone $fuel)->sum('total_cost'), 2);
        $maintenance = round((float) VehicleMaintenanceRecord::query()->where('vehicle_id', $v->id)
            ->where('status', MaintenanceStatus::Completed->value)->whereBetween('completed_at', [$from->utc(), $to->utc()])->sum('cost'), 2);
        $documents = $this->documentCost($v, $from, $to);
        $running = round($fuelCost + $maintenance, 2);
        $total = round($running + $documents, 2);
        $valid = $distance !== null && $distance > 0;

        return [
            'distance_km' => $valid ? $distance : null,
            'fuel_cost' => $fuelCost,
            'fuel_quantity' => round((float) (clone $fuel)->sum('quantity'), 3),
            'fuel_unit' => $v->energy_type?->unit()?->value,
            'maintenance_cost' => $maintenance,
            'document_cost' => $documents,
            'running_cost' => $running,
            'total_cost' => $total,
            'running_cost_per_km' => $valid ? round($running / $distance, 2) : null,
            'total_cost_per_km' => $valid ? round($total / $distance, 2) : null,
            'km_per_unit' => $this->efficiencyIn($v, $from, $to),
            'enough_data' => $valid,
            'reason' => $valid ? null : ($reason ?? 'No distance was recorded in this period.'),
        ];
    }

    /** @return array{0: ?float, 1: ?string} distance and, when there is none, why */
    public function distance(Vehicle $v, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $readings = $this->logs->readings($v);
        $inside = $readings->filter(fn ($r) => $r['at']->gte($from) && $r['at']->lte($to))->values();
        if ($inside->isEmpty()) {
            return [null, 'No odometer reading in this period.'];
        }
        $before = $readings->filter(fn ($r) => $r['at']->lt($from))->sortBy(fn ($r) => $r['at']->getTimestamp())->last();
        $start = $before['km'] ?? $inside->first()['km'];
        $end = $inside->max('km');
        if (! $before && $inside->count() === 1) {
            return [null, 'Only one odometer reading in this period, so the distance is unknown.'];
        }
        $distance = round($end - $start, 1);

        return $distance > 0 ? [$distance, null] : [null, 'The odometer did not move in this period.'];
    }

    /** Document cost spread by day over its valid dates; only days inside the period count. */
    public function documentCost(Vehicle $v, CarbonImmutable $from, CarbonImmutable $to): float
    {
        $tz = $from->getTimezone();
        $total = 0.0;
        $docs = VehicleDocument::query()->where('vehicle_id', $v->id)->whereNull('archived_at')->where('cost', '>', 0)->get();
        foreach ($docs as $d) {
            $start = CarbonImmutable::parse(($d->starts_on ?? $d->created_at)->toDateString(), $tz)->startOfDay();
            if (! $d->expires_on) {
                // Without an end date the cost cannot be spread: count it on its start day.
                $total += $start->betweenIncluded($from, $to) ? (float) $d->cost : 0;

                continue;
            }
            $end = CarbonImmutable::parse($d->expires_on->toDateString(), $tz)->startOfDay();
            if ($end->lt($start)) {
                continue;
            }
            $validDays = $start->diffInDays($end) + 1;
            $overlapStart = $start->max($from->startOfDay());
            $overlapEnd = $end->min($to->startOfDay());
            if ($overlapEnd->lt($overlapStart)) {
                continue;
            }
            $total += (float) $d->cost * (($overlapStart->diffInDays($overlapEnd) + 1) / $validDays);
        }

        return round($total, 2);
    }

    /** km per unit from full-tank to full-tank, for full tanks that fall inside the period. */
    private function efficiencyIn(Vehicle $v, CarbonImmutable $from, CarbonImmutable $to): ?float
    {
        $logs = VehicleFuelLog::query()->valid()->where('vehicle_id', $v->id)->whereNotNull('odometer_km')->orderBy('filled_at')->orderBy('id')->get();
        $km = 0.0;
        $qty = 0.0;
        $lastFull = null;
        $since = 0.0;
        foreach ($logs as $log) {
            if ($lastFull) {
                $since += (float) $log->quantity;
            }
            if ($log->is_full_tank) {
                if ($lastFull && $since > 0 && $log->filled_at->gte($from) && $log->filled_at->lte($to)) {
                    $km += (float) $log->odometer_km - (float) $lastFull->odometer_km;
                    $qty += $since;
                }
                $lastFull = $log;
                $since = 0.0;
            }
        }

        return $qty > 0 && $km > 0 ? round($km / $qty, 2) : null;
    }

    /** @param Collection<int, array<string, mixed>> $rows @return array<string, mixed> */
    private function fleet(Collection $rows): array
    {
        $valid = $rows->filter(fn ($r) => $r['enough_data']);
        $distance = round((float) $valid->sum('distance_km'), 1);
        $sum = fn (string $k, $set) => round((float) $set->sum($k), 2);

        return [
            'vehicles' => $rows->count(),
            'vehicles_with_distance' => $valid->count(),
            'distance_km' => $distance > 0 ? $distance : null,
            'fuel_cost' => $sum('fuel_cost', $rows),
            'maintenance_cost' => $sum('maintenance_cost', $rows),
            'document_cost' => $sum('document_cost', $rows),
            'running_cost' => $sum('running_cost', $rows),
            'total_cost' => $sum('total_cost', $rows),
            // Per km uses only vehicles with a valid distance, so costs and km match.
            'running_cost_per_km' => $distance > 0 ? round($valid->sum('running_cost') / $distance, 2) : null,
            'total_cost_per_km' => $distance > 0 ? round($valid->sum('total_cost') / $distance, 2) : null,
            'reason' => $distance > 0 ? null : 'Not enough data: no vehicle has a distance in this period.',
        ];
    }

    /** The fleet, month by month, for the 6 months ending with the period. @param Collection<int, Vehicle> $vehicles @return list<array<string, mixed>> */
    private function monthly(Collection $vehicles, CarbonImmutable $to): array
    {
        return collect(range(5, 0))->map(function ($ago) use ($vehicles, $to) {
            $start = $to->startOfMonth()->subMonths($ago);
            $fleet = $this->fleet($vehicles->map(fn ($v) => $this->vehiclePeriod($v, $start, $start->endOfMonth()))->values());

            return ['month' => $start->format('Y-m'), 'distance_km' => $fleet['distance_km'], 'running_cost' => $fleet['running_cost'], 'total_cost' => $fleet['total_cost'],
                'total_cost_per_km' => $fleet['total_cost_per_km']];
        })->values()->all();
    }

    /** @return Collection<int, Vehicle> */
    private function vehicles(array $f): Collection
    {
        return Vehicle::withTrashed()
            ->when($f['vehicle_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->when($f['vehicle_type'] ?? null, fn ($q, $t) => $q->where('vehicle_type', $t))
            ->when($f['energy_type'] ?? null, fn ($q, $t) => $q->where('energy_type', $t))
            ->orderBy('vehicle_code')->get();
    }
}
