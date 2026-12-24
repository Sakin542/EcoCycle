<?php

namespace Database\Factories;

use App\Enums\SmartBinStatus;
use App\Models\SmartBin;
use App\Models\WasteCategory;
use Database\Factories\Support\BangladeshLocations;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SmartBin> */
class SmartBinFactory extends Factory
{
    public function definition(): array
    {
        $place = BangladeshLocations::random();

        return [
            'bin_code' => 'BIN-'.fake()->unique()->numerify('#####'),
            'waste_category_id' => WasteCategory::factory(),
            'address_id' => null,
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
            'capacity' => fake()->randomElement([120, 240, 660, 1100]),
            'current_fill_percentage' => fake()->numberBetween(0, 95),
            'status' => SmartBinStatus::Active,
            'last_reading_at' => fake()->dateTimeBetween('-2 hours'),
            'name' => null,
            'bin_type' => 'street',
            'district' => $place['district'],
            'area' => 'Block '.fake()->randomLetter(),
        ];
    }
}
