<?php

namespace App\Services\Routing;

use App\Contracts\RouteDistanceCalculator;

/**
 * Great-circle (haversine) distance × ecocycle.routes.road_factor, at
 * ecocycle.routes.average_speed_kmh. An estimate: no roads, one-way streets or traffic.
 */
class StraightLineDistanceCalculator implements RouteDistanceCalculator
{
    private const EARTH_RADIUS_KM = 6371.0088;

    public function distanceKm(float $fromLat, float $fromLng, float $toLat, float $toLng): float
    {
        $dLat = deg2rad($toLat - $fromLat);
        $dLng = deg2rad($toLng - $fromLng);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($fromLat)) * cos(deg2rad($toLat)) * sin($dLng / 2) ** 2;
        $straight = 2 * self::EARTH_RADIUS_KM * asin(min(1.0, sqrt($a)));

        return $straight * (float) config('ecocycle.routes.road_factor', 1.3);
    }

    public function travelMinutes(float $km): float
    {
        $speed = max(1.0, (float) config('ecocycle.routes.average_speed_kmh', 20));

        return $km / $speed * 60;
    }
}
