<?php

namespace Database\Factories;

use App\Enums\CenterOperatingStatus;
use App\Enums\CenterVerificationStatus;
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
            // STEP 17: the center's own location; verified unless pending() / rejected().
            'division' => $place['division'],
            'district' => $place['district'],
            'upazila' => $place['upazila'],
            'street_address' => 'Plot '.fake()->numberBetween(1, 99).', Industrial Area',
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
            'processing_capacity' => fake()->randomElement([2000, 5000, 10000]),
            'status' => RecordStatus::Active,
            'operating_status' => CenterOperatingStatus::Open,
            'verification_status' => CenterVerificationStatus::Verified,
            'verified_at' => now(),
        ];
    }

    /** A manager's application waiting for an admin. */
    public function pending(): static
    {
        return $this->state(['verification_status' => CenterVerificationStatus::Pending, 'verified_at' => null]);
    }

    public function rejected(string $reason = 'Missing license'): static
    {
        return $this->state(['verification_status' => CenterVerificationStatus::Rejected, 'verified_at' => null, 'rejection_reason' => $reason]);
    }
}
