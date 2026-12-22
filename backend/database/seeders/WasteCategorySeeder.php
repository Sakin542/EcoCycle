<?php

namespace Database\Seeders;

use App\Enums\WasteUnit;
use App\Models\WasteCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/** Reference waste categories. Points values are starting defaults for admins to tune. */
class WasteCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['Plastic', 'PET bottles, containers and other recyclable plastics.', WasteUnit::Kilogram, true, 10],
            ['Paper & Cardboard', 'Newspaper, office paper, cartons and cardboard boxes.', WasteUnit::Kilogram, true, 5],
            ['Glass', 'Bottles and jars, sorted by colour where possible.', WasteUnit::Kilogram, true, 4],
            ['Metal', 'Aluminium cans, tin and scrap metal.', WasteUnit::Kilogram, true, 15],
            ['E-Waste', 'Phones, batteries, cables and small electronics.', WasteUnit::Item, true, 25],
            ['Organic', 'Food and garden waste for composting.', WasteUnit::Kilogram, true, 2],
            ['General Waste', 'Non-recyclable household waste.', WasteUnit::Kilogram, false, 0],
        ];

        foreach ($categories as $i => [$name, $description, $unit, $recyclable, $points]) {
            WasteCategory::withTrashed()->updateOrCreate(
                ['slug' => Str::slug($name)],
                [
                    'name' => $name,
                    'description' => $description,
                    'unit' => $unit,
                    'is_recyclable' => $recyclable,
                    'points_per_unit' => $points,
                    'is_active' => true,
                    'sort_order' => ($i + 1) * 10,
                ],
            );
        }
    }
}
