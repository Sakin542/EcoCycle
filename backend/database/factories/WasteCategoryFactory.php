<?php

namespace Database\Factories;

use App\Enums\WasteUnit;
use App\Models\WasteCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<WasteCategory> */
class WasteCategoryFactory extends Factory
{
    public function definition(): array
    {
        $name = Str::title(fake()->unique()->words(2, true));

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => fake()->sentence(),
            'icon' => null,
            'unit' => WasteUnit::Kilogram,
            'is_recyclable' => true,
            'is_biodegradable' => false,
            'points_per_unit' => fake()->randomFloat(2, 0, 20),
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
