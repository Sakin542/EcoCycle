<?php

namespace Database\Factories;

use App\Enums\WasteReportStatus;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteReport;
use Database\Factories\Support\BangladeshLocations;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WasteReport> */
class WasteReportFactory extends Factory
{
    public function definition(): array
    {
        $place = BangladeshLocations::random();

        return [
            'user_id' => User::factory(),
            'address_id' => null,
            'waste_category_id' => WasteCategory::factory(),
            'title' => fake()->randomElement(['Overflowing street bin', 'Dumped construction waste', 'Plastic waste in drain', 'Uncollected household waste']),
            'description' => fake()->sentence(12),
            'image_path' => null,
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
            'status' => WasteReportStatus::Pending,
            'reported_at' => fake()->dateTimeBetween('-30 days'),
        ];
    }
}
