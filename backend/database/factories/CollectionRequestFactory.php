<?php

namespace Database\Factories;

use App\Enums\CollectionRequestStatus;
use App\Enums\TimeSlot;
use App\Models\Address;
use App\Models\CollectionRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CollectionRequest> */
class CollectionRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            // The address belongs to the same user as the request.
            'address_id' => fn (array $attributes) => Address::factory()->create(['user_id' => $attributes['user_id']])->id,
            'requested_date' => fake()->dateTimeBetween('-10 days', '+10 days')->format('Y-m-d'),
            'preferred_time' => fake()->randomElement(TimeSlot::cases()),
            'status' => CollectionRequestStatus::Pending,
            'notes' => fake()->optional()->sentence(),
        ];
    }

    public function status(CollectionRequestStatus $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }
}
