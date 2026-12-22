<?php

namespace Database\Factories;

use App\Enums\WasteUnit;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WasteItem> */
class WasteItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'waste_category_id' => WasteCategory::factory(),
            'name' => ucfirst(fake()->unique()->words(2, true)),
            'description' => fake()->sentence(),
            'unit' => WasteUnit::Kilogram,
            'estimated_price' => fake()->randomFloat(2, 2, 80),
            'is_recyclable' => true,
            'is_active' => true,
        ];
    }
}
