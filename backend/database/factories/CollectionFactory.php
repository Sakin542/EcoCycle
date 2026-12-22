<?php

namespace Database\Factories;

use App\Enums\CollectionStatus;
use App\Models\Collection;
use App\Models\CollectionRequest;
use App\Models\Collector;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Collection> */
class CollectionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'collection_request_id' => CollectionRequest::factory(),
            'collector_id' => Collector::factory(),
            'vehicle_id' => Vehicle::factory(),
            'actual_collection_date' => null,
            'actual_weight' => null,
            'collection_status' => CollectionStatus::Scheduled,
            'notes' => null,
            'proof_image_path' => null,
        ];
    }

    public function collected(): static
    {
        return $this->state(fn () => [
            'collection_status' => CollectionStatus::Collected,
            'actual_collection_date' => fake()->dateTimeBetween('-7 days'),
            'actual_weight' => fake()->randomFloat(2, 2, 40),
        ]);
    }
}
