<?php

namespace App\Contracts;

/**
 * Distance and travel time between two points, for route planning (STEP 13).
 * The default (StraightLineDistanceCalculator) is an estimate without roads or traffic;
 * a road-network or traffic-aware calculator can be bound instead (STEP 39).
 */
interface RouteDistanceCalculator
{
    /** Estimated travel distance in km. */
    public function distanceKm(float $fromLat, float $fromLng, float $toLat, float $toLng): float;

    /** Estimated travel time in minutes for a distance from distanceKm(). */
    public function travelMinutes(float $km): float;
}
