<?php

namespace Database\Factories;

use App\Enums\TrackingStatus;
use App\Models\Collection;
use App\Models\WasteTracking;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WasteTracking> */
class WasteTrackingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'collection_id' => Collection::factory(),
            'status' => TrackingStatus::EnRoute,
            'latitude' => fake()->latitude(20.7, 26.6),
            'longitude' => fake()->longitude(88.0, 92.7),
            'location_description' => null,
            'recorded_at' => now(),
        ];
    }
}
