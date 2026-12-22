<?php

namespace Database\Factories;

use App\Enums\RecordStatus;
use App\Models\RecyclingCenter;
use Database\Factories\Support\BangladeshLocations;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RecyclingCenter> */
class RecyclingCenterFactory extends Factory
{
    public function definition(): array
    {
        $place = BangladeshLocations::random();

        return [
            'name' => $place['district'].' '.fake()->randomElement(['Green', 'Eco', 'Circular', 'Renew']).' Recycling Centre',
            'registration_number' => 'RC-'.fake()->unique()->numerify('######'),
            'address_id' => null,
            'manager_id' => null,
            'contact_person' => fake()->name(),
            'phone' => '+8801'.fake()->numerify('#########'),
            'email' => fake()->unique()->safeEmail(),
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
            'processing_capacity' => fake()->randomElement([2000, 5000, 10000]),
            'status' => RecordStatus::Active,
        ];
    }
}
