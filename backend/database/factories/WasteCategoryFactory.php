<?php

namespace Database\Factories;

use App\Enums\Biodegradability;
use App\Enums\CatalogStatus;
use App\Enums\Recyclability;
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
            'recyclable' => Recyclability::Yes,
            'biodegradable' => Biodegradability::No,
            'points_per_unit' => fake()->randomFloat(2, 0, 20),
            'status' => CatalogStatus::Active,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['status' => CatalogStatus::Inactive]);
    }
}
