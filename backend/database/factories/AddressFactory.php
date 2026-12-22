<?php

namespace Database\Factories;

use App\Enums\AddressType;
use App\Models\Address;
use App\Models\User;
use Database\Factories\Support\BangladeshLocations;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Address> */
class AddressFactory extends Factory
{
    public function definition(): array
    {
        $place = BangladeshLocations::random();

        return [
            'user_id' => User::factory(),
            'address_type' => AddressType::Home,
            'division' => $place['division'],
            'district' => $place['district'],
            'upazila' => $place['upazila'],
            'area' => 'Block '.fake()->randomLetter(),
            'street_address' => 'House '.fake()->numberBetween(1, 120).', Road '.fake()->numberBetween(1, 30),
            'postal_code' => (string) fake()->numberBetween(1000, 9499),
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
            'is_default' => true,
        ];
    }

    /** An address not owned by a resident (centres, organisations, bins). */
    public function unowned(): static
    {
        return $this->state(fn () => ['address_type' => AddressType::Business, 'is_default' => false]);
    }
}
