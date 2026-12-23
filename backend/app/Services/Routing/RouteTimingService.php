<?php

namespace App\Services\Routing;

use App\Contracts\RouteDistanceCalculator;
use App\Enums\RouteStopStatus;
use App\Models\CollectionRoute;
use App\Models\CollectionRouteStop;
use App\Models\PickupTimeSlot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Estimated arrival time at every stop (STEP 13): travel by RouteDistanceCalculator plus each
 * stop's service minutes, from the route's start time. Arriving before a stop's booked slot
 * opens means waiting for it. Stops without a location get no time. Warns when an arrival is
 * after the pickup's slot or outside the collection operating hours.
 * All results are ESTIMATES (no real roads or traffic).
 */
class RouteTimingService
{
    public function __construct(private readonly RouteDistanceCalculator $distance) {}

    /**
     * When the route is planned to start: its own time; else its slot's start; else (a
     * whole-day route) the earliest booked slot among its stops; else opening time.
     *
     * @param  Collection<int, CollectionRouteStop>|null  $stops  with collectionRequest.timeSlot loaded
     */
    public function startAt(CollectionRoute $route, ?Collection $stops = null): Carbon
    {
        $tz = config('ecocycle.collection.timezone');
        if ($route->planned_start_at) {
            return $route->planned_start_at->copy()->setTimezone($tz);
        }
        $date = Carbon::parse($route->service_date->toDateString(), $tz);
        $opens = Carbon::parse($date->toDateString().' '.config('ecocycle.collection.operating_hours.start'), $tz);
        $slot = $route->pickup_time_slot_id ? PickupTimeSlot::find($route->pickup_time_slot_id) : null;
        if ($slot) {
            return $slot->startsAt($date);
        }
        $earliest = ($stops ?? collect())
            ->map(fn ($s) => $s->relationLoaded('collectionRequest') ? $s->collectionRequest?->timeSlot?->startsAt($date) : null)
            ->filter()->sort()->first();

        return $earliest && $earliest->gt($opens) ? $earliest : $opens;
    }

    /**
     * Plans stops in the given order. With $from (the collector's position or last finished
     * stop) and $fromTime, only the given stops are timed from there (a route in progress).
     *
     * @param  Collection<int, CollectionRouteStop>  $stops  with collectionRequest.timeSlot loaded
     * @param  array{0: float, 1: float}|null  $from
     * @return array{stops: array<int, array{arrival: ?Carbon, leg_km: ?float, warnings: list<string>}>, distance_km: float, minutes: int, ends_at: Carbon}
     */
    public function plan(CollectionRoute $route, Collection $stops, ?array $from = null, ?Carbon $fromTime = null): array
    {
        $tz = config('ecocycle.collection.timezone');
        $start = $fromTime ? $fromTime->copy()->setTimezone($tz) : $this->startAt($route, $stops);
        $cursor = $start->copy();
        $at = $from ?? ($route->hasStart() ? [(float) $route->start_latitude, (float) $route->start_longitude] : null);
        $km = 0.0;
        $out = [];

        $date = Carbon::parse($route->service_date->toDateString(), $tz);
        $opens = Carbon::parse($date->toDateString().' '.config('ecocycle.collection.operating_hours.start'), $tz);
        $closes = Carbon::parse($date->toDateString().' '.config('ecocycle.collection.operating_hours.end'), $tz);

        foreach ($stops as $stop) {
            if (! $stop->hasLocation()) {
                $out[$stop->id] = ['arrival' => null, 'leg_km' => null, 'warnings' => ['Location missing: no arrival time can be estimated.']];

                continue;
            }
            $here = [(float) $stop->latitude, (float) $stop->longitude];
            $leg = $at ? $this->distance->distanceKm($at[0], $at[1], $here[0], $here[1]) : 0.0;
            $km += $leg;
            $arrival = $cursor->copy()->addSeconds((int) round($this->distance->travelMinutes($leg) * 60));

            $warnings = [];
            $slot = $stop->relationLoaded('collectionRequest') ? $stop->collectionRequest?->timeSlot : null;
            // Early for the booked slot: the collector waits until it opens.
            if ($slot && $arrival->lt($slot->startsAt($date))) {
                $arrival = $slot->startsAt($date);
            }
            if ($slot && $arrival->gt($slot->endsAt($date))) {
                $warnings[] = "Arrival about {$arrival->format('H:i')} is outside the pickup slot {$slot->window()}.";
            }
            if ($arrival->lt($opens) || $arrival->gt($closes)) {
                $warnings[] = "Arrival about {$arrival->format('H:i')} is outside operating hours ({$opens->format('H:i')}–{$closes->format('H:i')}).";
            }

            $out[$stop->id] = ['arrival' => $arrival, 'leg_km' => round($leg, 2), 'warnings' => $warnings];
            $cursor = $arrival->copy()->addMinutes((int) $stop->service_minutes);
            $at = $here;
        }

        if ($at && $route->hasEnd()) {
            $leg = $this->distance->distanceKm($at[0], $at[1], (float) $route->end_latitude, (float) $route->end_longitude);
            $km += $leg;
            $cursor->addSeconds((int) round($this->distance->travelMinutes($leg) * 60));
        }

        return ['stops' => $out, 'distance_km' => round($km, 2), 'minutes' => (int) round($start->diffInSeconds($cursor) / 60), 'ends_at' => $cursor];
    }

    /**
     * Writes the plan: every stop's planned arrival and the route's distance and minutes.
     * In progress, only the stops still pending are re-timed, from the last finished stop
     * and now; finished stops keep their planned times (the baseline for "late").
     */
    public function apply(CollectionRoute $route): void
    {
        $stops = $route->stops()->with('collectionRequest.timeSlot')->get();
        $appTz = config('app.timezone');

        if ($route->status->value === 'in_progress') {
            $done = $stops->filter(fn ($s) => ! $s->status->isOpen() || $s->status === RouteStopStatus::Arrived);
            $last = $done->filter(fn ($s) => $s->hasLocation())->last();
            $pending = $stops->filter(fn ($s) => $s->status === RouteStopStatus::Pending)->values();
            $plan = $this->plan($route, $pending, $last ? [(float) $last->latitude, (float) $last->longitude] : null, now());
        } else {
            $pending = $stops;
            $plan = $this->plan($route, $stops);
            $route->forceFill(['planned_distance_km' => $plan['distance_km'], 'planned_minutes' => $plan['minutes']])->save();
        }

        foreach ($pending as $stop) {
            $arrival = $plan['stops'][$stop->id]['arrival'] ?? null;
            $stop->forceFill(['planned_arrival_at' => $arrival?->copy()->setTimezone($appTz)])->save();
        }
    }
}
