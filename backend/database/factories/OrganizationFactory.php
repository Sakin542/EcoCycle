<?php

namespace Database\Factories;

use App\Enums\OrganizationType;
use App\Enums\RecordStatus;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Organization> */
class OrganizationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->company().' '.fake()->randomElement(['Foundation', 'Society', 'Trust']),
            'organization_type' => fake()->randomElement(OrganizationType::cases()),
            'registration_number' => 'ORG-'.fake()->unique()->numerify('######'),
            'contact_person' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+8801'.fake()->numerify('#########'),
            'address_id' => null,
            'description' => fake()->sentence(12),
            'status' => RecordStatus::Active,
        ];
    }
}
