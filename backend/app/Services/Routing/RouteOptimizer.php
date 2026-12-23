<?php

namespace App\Services\Routing;

use App\Contracts\RouteDistanceCalculator;

/**
 * Orders route stops to shorten the trip (STEP 13): nearest neighbour from the start point,
 * then 2-opt with the start and end points held in place.
 *
 * Deterministic: the same input always gives the same order. Ties are broken by the stop's
 * place in the current order, and 2-opt applies the first improving swap it finds in a fixed
 * scan order. The result is never longer than the current order: if no shorter order is
 * found, the current one is returned unchanged.
 *
 * Without a start point the first stop of the current order stays first. Without an end
 * point the route ends at whichever stop is last. Distances come from RouteDistanceCalculator
 * (an estimate), so "shorter" means shorter by that estimate.
 */
class RouteOptimizer
{
    private const EPSILON = 1e-9;

    private const MAX_PASSES = 500;

    public function __construct(private readonly RouteDistanceCalculator $distance) {}

    /**
     * @param  array{0: float, 1: float}|null  $start  [lat, lng]
     * @param  array{0: float, 1: float}|null  $end  [lat, lng]
     * @param  list<array{key: int|string, lat: float, lng: float}>  $points  in the current order
     * @return array{order: list<int|string>, before_km: float, after_km: float, improved: bool}
     */
    public function optimize(?array $start, ?array $end, array $points): array
    {
        $points = array_values($points);
        $current = array_keys($points);
        $before = $this->length($current, $start, $end, $points);

        if (count($points) < 2) {
            return ['order' => array_map(fn ($i) => $points[$i]['key'], $current), 'before_km' => $before, 'after_km' => $before, 'improved' => false];
        }

        $tour = $this->nearestNeighbour($start, $points);
        $tour = $this->twoOpt($tour, $start, $end, $points);
        $after = $this->length($tour, $start, $end, $points);

        // Never return a longer (or equal) route than the one staff already have.
        if ($after >= $before - self::EPSILON) {
            $tour = $current;
            $after = $before;
        }

        return [
            'order' => array_map(fn ($i) => $points[$i]['key'], $tour),
            'before_km' => $before,
            'after_km' => $after,
            'improved' => $tour !== $current,
        ];
    }

    /**
     * Total length of start → stops in this order → end, in km.
     *
     * @param  list<int>  $order  indexes into $points
     * @param  list<array{key: int|string, lat: float, lng: float}>  $points
     */
    public function length(array $order, ?array $start, ?array $end, array $points): float
    {
        $total = 0.0;
        $prev = $start;
        foreach ($order as $i) {
            $here = [$points[$i]['lat'], $points[$i]['lng']];
            if ($prev !== null) {
                $total += $this->d($prev, $here);
            }
            $prev = $here;
        }
        if ($end !== null && $prev !== null) {
            $total += $this->d($prev, $end);
        }

        return $total;
    }

    /** @return list<int> */
    private function nearestNeighbour(?array $start, array $points): array
    {
        $left = array_keys($points);
        $tour = [];
        if ($start === null) {
            // No start point: the current first stop stays first.
            $tour[] = array_shift($left);
            $at = [$points[$tour[0]]['lat'], $points[$tour[0]]['lng']];
        } else {
            $at = $start;
        }

        while ($left !== []) {
            $bestPos = 0;
            $bestDist = INF;
            foreach ($left as $pos => $i) {
                $dist = $this->d($at, [$points[$i]['lat'], $points[$i]['lng']]);
                // Strictly shorter only: on a tie the stop earlier in the current order wins.
                if ($dist < $bestDist - self::EPSILON) {
                    $bestDist = $dist;
                    $bestPos = $pos;
                }
            }
            $next = $left[$bestPos];
            unset($left[$bestPos]);
            $left = array_values($left);
            $tour[] = $next;
            $at = [$points[$next]['lat'], $points[$next]['lng']];
        }

        return $tour;
    }

    /**
     * 2-opt: reverse the stretch tour[i..k] whenever that shortens the trip, until no
     * reversal helps. With no start point, the first stop is fixed and is never moved.
     *
     * @param  list<int>  $tour
     * @return list<int>
     */
    private function twoOpt(array $tour, ?array $start, ?array $end, array $points): array
    {
        $n = count($tour);
        $first = $start === null ? 1 : 0;
        $coord = fn (int $i) => [$points[$i]['lat'], $points[$i]['lng']];

        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $improved = false;
            for ($i = $first; $i < $n - 1 && ! $improved; $i++) {
                for ($k = $i + 1; $k < $n && ! $improved; $k++) {
                    $prev = $i === 0 ? $start : $coord($tour[$i - 1]);
                    $next = $k === $n - 1 ? $end : $coord($tour[$k + 1]);
                    $a = $coord($tour[$i]);
                    $b = $coord($tour[$k]);

                    $old = ($prev ? $this->d($prev, $a) : 0.0) + ($next ? $this->d($b, $next) : 0.0);
                    $new = ($prev ? $this->d($prev, $b) : 0.0) + ($next ? $this->d($a, $next) : 0.0);
                    if ($new < $old - self::EPSILON) {
                        $tour = array_merge(array_slice($tour, 0, $i), array_reverse(array_slice($tour, $i, $k - $i + 1)), array_slice($tour, $k + 1));
                        $improved = true;
                    }
                }
            }
            if (! $improved) {
                break;
            }
        }

        return $tour;
    }

    /** @param array{0: float, 1: float} $a @param array{0: float, 1: float} $b */
    private function d(array $a, array $b): float
    {
        return $this->distance->distanceKm((float) $a[0], (float) $a[1], (float) $b[0], (float) $b[1]);
    }
}
