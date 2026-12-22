<?php

namespace Database\Factories;

use App\Enums\CollectorAvailability;
use App\Enums\RoleSlug;
use App\Enums\VerificationStatus;
use App\Models\Collector;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Collector> */
class CollectorFactory extends Factory
{
    public function definition(): array
    {
        return [
            // Needs roles seeded (RolePermissionSeeder) because the user gets the agent role.
            'user_id' => User::factory()->withRole(RoleSlug::CollectionAgent),
            'employee_code' => 'EMP-'.fake()->unique()->numerify('#####'),
            'availability_status' => CollectorAvailability::Available,
            'verification_status' => VerificationStatus::Verified,
            'joining_date' => fake()->dateTimeBetween('-3 years', '-1 month')->format('Y-m-d'),
        ];
    }
}
