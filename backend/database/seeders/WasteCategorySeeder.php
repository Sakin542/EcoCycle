<?php

namespace Database\Seeders;

use App\Enums\WasteUnit;
use App\Models\WasteCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Reference waste categories. Points values are starting defaults for admins to tune.
 * Safe to re-run: rows are matched by slug, and categories renamed since STEP 03
 * are updated in place (never duplicated).
 */
class WasteCategorySeeder extends Seeder
{
    /** Old slug => new name, for categories renamed in STEP 05. */
    private const RENAMED = [
        'paper-cardboard' => 'Paper',
        'e-waste' => 'Electronic',
    ];

    public function run(): void
    {
        foreach (self::RENAMED as $oldSlug => $newName) {
            $newSlug = Str::slug($newName);

            if (! WasteCategory::withTrashed()->where('slug', $newSlug)->exists()) {
                WasteCategory::withTrashed()->where('slug', $oldSlug)->update(['name' => $newName, 'slug' => $newSlug]);
            }
        }

        // name, description, unit, recyclable, biodegradable, points per unit, icon
        $categories = [
            ['Plastic', 'PET bottles, containers, bags and other plastics.', WasteUnit::Kilogram, true, false, 10, 'bottle'],
            ['Paper', 'Newspaper, office paper, cartons and cardboard.', WasteUnit::Kilogram, true, true, 5, 'newspaper'],
            ['Glass', 'Bottles and jars, sorted by colour where possible.', WasteUnit::Kilogram, true, false, 4, 'glass-water'],
            ['Metal', 'Aluminium cans, tin and scrap metal.', WasteUnit::Kilogram, true, false, 15, 'can'],
            ['Organic', 'Food and garden waste for composting.', WasteUnit::Kilogram, false, true, 2, 'leaf'],
            ['Electronic', 'Phones, chargers, cables and small electronics.', WasteUnit::Item, true, false, 25, 'cpu'],
            ['Textile', 'Clothes, fabric offcuts and other textiles.', WasteUnit::Kilogram, true, true, 6, 'shirt'],
            ['Hazardous', 'Batteries, paint, chemicals and medical waste. Needs special handling.', WasteUnit::Kilogram, false, false, 0, 'triangle-alert'],
            ['General Waste', 'Non-recyclable household waste.', WasteUnit::Kilogram, false, false, 0, 'trash'],
        ];

        foreach ($categories as $i => [$name, $description, $unit, $recyclable, $biodegradable, $points, $icon]) {
            WasteCategory::withTrashed()->updateOrCreate(
                ['slug' => Str::slug($name)],
                [
                    'name' => $name,
                    'description' => $description,
                    'icon' => $icon,
                    'unit' => $unit,
                    'is_recyclable' => $recyclable,
                    'is_biodegradable' => $biodegradable,
                    'points_per_unit' => $points,
                    'is_active' => true,
                    'sort_order' => ($i + 1) * 10,
                ],
            );
        }
    }
}
