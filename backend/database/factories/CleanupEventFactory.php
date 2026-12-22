<?php

namespace Database\Factories;

use App\Enums\CleanupEventStatus;
use App\Models\CleanupEvent;
use Database\Factories\Support\BangladeshLocations;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CleanupEvent> */
class CleanupEventFactory extends Factory
{
    public function definition(): array
    {
        $place = BangladeshLocations::random();

        return [
            'organization_id' => null,
            'title' => fake()->randomElement(['Riverbank Cleanup', 'Park Cleanup Morning', 'Beach Plastic Drive', 'Neighbourhood Sweep']).' · '.$place['upazila'],
            'description' => fake()->sentence(16),
            'location' => $place['upazila'].', '.$place['district'],
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
            'event_date' => fake()->dateTimeBetween('+3 days', '+60 days')->format('Y-m-d'),
            'start_time' => '08:00:00',
            'end_time' => '11:00:00',
            'participant_limit' => fake()->randomElement([null, 30, 50, 100]),
            'status' => CleanupEventStatus::Published,
        ];
    }
}
