<?php

namespace Database\Factories;

use App\Enums\CatalogStatus;
use App\Enums\WasteUnit;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<WasteItem> */
class WasteItemFactory extends Factory
{
    public function definition(): array
    {
        $name = ucfirst(fake()->unique()->words(2, true));

        return [
            'waste_category_id' => WasteCategory::factory(),
            'name' => $name,
            // Random suffix: the same name may appear in two categories, slugs are global.
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'description' => fake()->sentence(),
            'unit' => WasteUnit::Kilogram,
            'estimated_price' => fake()->randomFloat(2, 2, 80),
            'is_recyclable' => true,
            'status' => CatalogStatus::Active,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['status' => CatalogStatus::Inactive]);
    }
}
