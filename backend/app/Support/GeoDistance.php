<?php

namespace App\Support;

/** Distances on the Earth's surface (STEP 15). */
final class GeoDistance
{
    /** Great-circle distance in metres (haversine). */
    public static function meters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * 6371000 * asin(min(1.0, sqrt($a)));
    }

    /** Degrees of latitude / longitude that cover $meters around $lat. @return array{0: float, 1: float} */
    public static function box(float $lat, float $meters): array
    {
        return [$meters / 111320, $meters / (111320 * max(0.1, cos(deg2rad($lat))))];
    }
}
