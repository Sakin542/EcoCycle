<?php

namespace Database\Seeders;

use App\Enums\CatalogStatus;
use App\Enums\WasteUnit;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Common items per category with indicative buying prices (BDT per unit; null = no buying price).
 * Safe to re-run: items are matched by category + name (archived ones included); new ones are
 * created, and existing ones only get blank fields filled. Admin edits are never overwritten.
 */
class WasteItemSeeder extends Seeder
{
    /** category slug => [[name, unit, price, recyclable, description], ...] */
    private const ITEMS = [
        'organic' => [
            ['Food scraps', 'kg', null, false, 'Leftover food, vegetable and fruit peels, tea leaves and eggshells.'],
            ['Garden waste', 'kg', null, false, 'Leaves, grass cuttings, flowers and small branches.'],
        ],
        'plastic' => [
            ['PET bottles', 'kg', 35, true, 'Clear drink and water bottles marked 1 (PET).'],
            ['HDPE containers', 'kg', 30, true, 'Milk, shampoo and detergent containers marked 2 (HDPE).'],
            ['Plastic bags', 'kg', 8, true, 'Shopping and carry bags, clean and dry.'],
            ['PP tubs and containers', 'kg', 20, true, 'Food tubs, buckets and caps marked 5 (PP).'],
        ],
        'paper' => [
            ['Newspaper', 'kg', 18, true, 'Old newspapers and magazines.'],
            ['Cardboard boxes', 'kg', 15, true, 'Flattened corrugated boxes and cartons.'],
            ['Office paper', 'kg', 20, true, 'Printed and plain office paper.'],
            ['Books and notebooks', 'kg', 16, true, 'Old books, exercise books and notebooks without plastic covers.'],
        ],
        'glass' => [
            ['Glass bottles', 'kg', 4, true, 'Drink, sauce and medicine bottles.'],
            ['Glass jars', 'kg', 4, true, 'Food jars with lids removed.'],
            ['Broken glass', 'kg', 2, true, 'Broken bottle glass, wrapped safely.'],
        ],
        'metal' => [
            ['Aluminium cans', 'kg', 120, true, 'Drink cans, rinsed and flattened.'],
            ['Scrap iron', 'kg', 45, true, 'Iron rods, sheets and broken iron items.'],
            ['Copper wire', 'kg', 650, true, 'Stripped or insulated copper wire.'],
            ['Steel utensils', 'kg', 50, true, 'Old pots, pans and steel kitchenware.'],
        ],
        'e-waste' => [
            ['Mobile phones', 'item', 150, true, 'Old or broken phones, with personal data erased.'],
            ['Chargers and cables', 'kg', 60, true, 'Chargers, adapters, cables and earphones.'],
            ['Laptops', 'item', 900, true, 'Old laptops and notebooks, kept whole.'],
            ['Small appliances', 'item', 100, true, 'Irons, kettles, fans, radios and similar devices.'],
        ],
        'hazardous' => [
            ['Batteries', 'kg', 25, true, 'Household, phone and vehicle batteries. Tape the terminals.'],
            ['Paint containers', 'kg', null, false, 'Tins with paint, thinner or varnish left inside.'],
            ['Expired medicines', 'kg', null, false, 'Tablets, syrups and ointments past their date, in original packs.'],
            ['Fluorescent tubes and CFL bulbs', 'item', null, false, 'Tube lights and energy-saving bulbs; they contain mercury.'],
        ],
        'construction' => [
            ['Brick and concrete rubble', 'kg', 1, true, 'Broken bricks, concrete and plaster from repairs.'],
            ['Timber offcuts', 'kg', 5, true, 'Untreated wood pieces, doors and frames.'],
            ['Tiles and ceramics', 'kg', null, false, 'Broken floor and wall tiles, sinks and ceramics.'],
        ],
        'general-waste' => [
            ['Mixed household waste', 'kg', null, false, 'Everyday waste left after sorting out recyclables and food.'],
            ['Diapers and sanitary waste', 'kg', null, false, 'Used diapers and sanitary products, bagged securely.'],
            ['Snack wrappers', 'kg', null, false, 'Chip packets and multi-layer wrappers that cannot be recycled.'],
        ],
    ];

    public function run(): void
    {
        foreach (self::ITEMS as $slug => $items) {
            $category = WasteCategory::withTrashed()->where('slug', $slug)->first();

            if (! $category) {
                continue; // WasteCategorySeeder runs first; skip quietly if a category was removed.
            }

            foreach ($items as [$name, $unit, $price, $recyclable, $description]) {
                $item = WasteItem::withTrashed()->where('waste_category_id', $category->id)->where('name', $name)->first();

                if (! $item) {
                    $item = new WasteItem([
                        'waste_category_id' => $category->id,
                        'name' => $name,
                        'description' => $description,
                        'unit' => WasteUnit::from($unit),
                        'estimated_price' => $price,
                        'is_recyclable' => $recyclable,
                    ]);
                    $item->slug = $this->uniqueSlug($name, $slug);
                    $item->forceFill(['status' => CatalogStatus::Active])->save();

                    continue;
                }

                if (blank($item->description)) {
                    $item->description = $description;
                }
                // The old seeder used 0 for "no buying price"; null now says that.
                if ($price === null && $item->getRawOriginal('estimated_price') !== null && (float) $item->estimated_price === 0.0) {
                    $item->estimated_price = null;
                }
                if ($item->isDirty()) {
                    $item->save();
                }
            }
        }
    }

    private function uniqueSlug(string $name, string $categorySlug): string
    {
        $slug = Str::slug($name);

        if (! WasteItem::withTrashed()->where('slug', $slug)->exists()) {
            return $slug;
        }

        $base = "{$categorySlug}-{$slug}";
        $slug = $base;
        for ($i = 2; WasteItem::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
