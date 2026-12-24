<?php

namespace App\Services\Routing;

use App\Enums\RouteStatus;
use App\Models\CollectionRouteStop;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * On-time statistics for routes (STEP 13). A stop is ON TIME when the collector arrived inside
 * the pickup's slot, with ecocycle.routes.on_time_tolerance_minutes either side; EARLY or LATE
 * otherwise. A stop with no arrival time (skipped, not reached, or completed without pressing
 * "arrived"), or with no slot, is NOT MEASURED and never counted as on time.
 */
class RouteStatisticsService
{
    /**
     * @param  array{from: string, to: string, collector_id?: ?int}  $filters
     * @return array<string, mixed>
     */
    public function onTime(array $filters): array
    {
        $tz = config('ecocycle.collection.timezone');
        $tolerance = (int) config('ecocycle.routes.on_time_tolerance_minutes');

        $rows = CollectionRouteStop::query()
            ->where('stop_type', 'pickup') // STEP 16: on-time is about residents' pickups, not bin stops
            ->whereHas('route', fn ($q) => $q->whereIn('status', [RouteStatus::InProgress->value, RouteStatus::Completed->value])
                ->whereDate('service_date', '>=', $filters['from'])->whereDate('service_date', '<=', $filters['to'])
                ->when($filters['collector_id'] ?? null, fn ($w, $c) => $w->where('collector_id', $c)))
            ->with(['route:id,route_code,name,service_date,collector_id', 'route.collector:id,user_id', 'route.collector.user:id,name',
                'collectionRequest' => fn ($q) => $q->withTrashed()->select('id', 'address_id', 'pickup_time_slot_id')->with(['timeSlot', 'address' => fn ($a) => $a->withTrashed()->select('id', 'district', 'area')])])
            ->get()
            ->map(function (CollectionRouteStop $stop) use ($tz, $tolerance) {
                $slot = $stop->collectionRequest?->timeSlot;
                $result = 'not_measured';
                if ($stop->arrived_at && $slot) {
                    $date = Carbon::parse($stop->route->service_date->toDateString(), $tz);
                    $arrived = $stop->arrived_at->copy()->setTimezone($tz);
                    $result = match (true) {
                        $arrived->lt($slot->startsAt($date)->subMinutes($tolerance)) => 'early',
                        $arrived->gt($slot->endsAt($date)->addMinutes($tolerance)) => 'late',
                        default => 'on_time',
                    };
                }
                $address = $stop->collectionRequest?->address;

                return [
                    'result' => $result,
                    'collector' => [$stop->route->collector_id, $stop->route->collector?->user?->name ?? 'Unassigned'],
                    'route' => [$stop->route->id, "{$stop->route->route_code} · {$stop->route->name}"],
                    'area' => [trim(($address?->district ?? 'Unknown').($address?->area ? ' · '.$address->area : '')), null],
                ];
            });

        return [
            'from' => $filters['from'],
            'to' => $filters['to'],
            'tolerance_minutes' => $tolerance,
            'definition' => "On time = arrived inside the pickup slot, ±{$tolerance} minutes. Stops without an arrival time are not measured.",
            'totals' => $this->summarise($rows),
            'by_collector' => $this->group($rows, 'collector'),
            'by_route' => $this->group($rows, 'route'),
            'by_area' => $this->group($rows, 'area'),
        ];
    }

    /** @param Collection<int, array<string, mixed>> $rows */
    private function group(Collection $rows, string $key): array
    {
        return $rows->groupBy(fn ($r) => $r[$key][0] ?? $r[$key][1])
            ->map(fn (Collection $g) => ['id' => $key === 'area' ? null : $g->first()[$key][0], 'label' => $key === 'area' ? $g->first()[$key][0] : $g->first()[$key][1]] + $this->summarise($g))
            ->sortByDesc('stops')->values()->all();
    }

    /** @param Collection<int, array<string, mixed>> $rows */
    private function summarise(Collection $rows): array
    {
        $count = fn (string $r) => $rows->where('result', $r)->count();
        $measured = $rows->count() - $count('not_measured');

        return [
            'stops' => $rows->count(),
            'measured' => $measured,
            'on_time' => $count('on_time'),
            'early' => $count('early'),
            'late' => $count('late'),
            'not_measured' => $count('not_measured'),
            // Share of MEASURED stops; null when nothing could be measured.
            'on_time_rate' => $measured ? round($count('on_time') / $measured * 100, 1) : null,
        ];
    }
}
