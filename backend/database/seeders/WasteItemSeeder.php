<?php

namespace Database\Seeders;

use App\Enums\WasteUnit;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use Illuminate\Database\Seeder;

/** Common items per category with indicative buying prices (BDT). Matched by category + name. */
class WasteItemSeeder extends Seeder
{
    /** category slug => [[name, unit, price per unit, recyclable], ...] */
    private const ITEMS = [
        'plastic' => [['PET bottles', 'kg', 35, true], ['HDPE containers', 'kg', 30, true], ['Plastic bags', 'kg', 8, true]],
        'paper' => [['Newspaper', 'kg', 18, true], ['Cardboard boxes', 'kg', 15, true], ['Office paper', 'kg', 20, true]],
        'glass' => [['Glass bottles', 'kg', 4, true], ['Broken glass', 'kg', 2, true]],
        'metal' => [['Aluminium cans', 'kg', 120, true], ['Scrap iron', 'kg', 45, true], ['Copper wire', 'kg', 650, true]],
        'organic' => [['Food scraps', 'kg', 0, false], ['Garden waste', 'kg', 0, false]],
        'electronic' => [['Mobile phones', 'item', 150, true], ['Chargers and cables', 'kg', 60, true], ['Laptops', 'item', 900, true]],
        'textile' => [['Used clothes', 'kg', 10, true], ['Fabric offcuts', 'kg', 6, true]],
        'hazardous' => [['Batteries', 'kg', 25, true], ['Paint containers', 'kg', 0, false]],
    ];

    public function run(): void
    {
        foreach (self::ITEMS as $slug => $items) {
            $category = WasteCategory::where('slug', $slug)->first();

            if (! $category) {
                continue; // WasteCategorySeeder runs first; skip quietly if a category was removed.
            }

            foreach ($items as [$name, $unit, $price, $recyclable]) {
                WasteItem::withTrashed()->updateOrCreate(
                    ['waste_category_id' => $category->id, 'name' => $name],
                    ['unit' => WasteUnit::from($unit), 'estimated_price' => $price, 'is_recyclable' => $recyclable, 'is_active' => true],
                );
            }
        }
    }
}
