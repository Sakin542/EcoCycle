<?php

namespace Database\Factories;

use App\Enums\ComplaintPriority;
use App\Enums\ComplaintStatus;
use App\Models\Complaint;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Complaint> */
class ComplaintFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'collection_request_id' => null,
            'subject' => fake()->randomElement(['Pickup was missed', 'Collector arrived late', 'Waste left behind', 'Wrong weight recorded']),
            'description' => fake()->sentence(14),
            'image_path' => null,
            'priority' => ComplaintPriority::Medium,
            'status' => ComplaintStatus::Open,
            'resolution_notes' => null,
            'resolved_at' => null,
        ];
    }
}
