<?php

namespace Tests\Feature\Database;

use App\Enums\CatalogStatus;
use App\Enums\Recyclability;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use Database\Seeders\WasteCategorySeeder;
use Database\Seeders\WasteItemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WasteCatalogueSeederTest extends TestCase
{
    use RefreshDatabase;

    private function seedCatalogue(): void
    {
        $this->seed(WasteCategorySeeder::class);
        $this->seed(WasteItemSeeder::class);
    }

    public function test_nine_categories_with_guidance_and_items_are_seeded_repeatably(): void
    {
        $this->seedCatalogue();
        $categories = WasteCategory::count();
        $items = WasteItem::count();
        $this->seedCatalogue();

        $this->assertSame(9, $categories);
        $this->assertSame($categories, WasteCategory::count());
        $this->assertSame($items, WasteItem::count());

        foreach (WasteCategory::with('wasteItems')->get() as $category) {
            $this->assertNotEmpty($category->disposal_guidance, "{$category->slug} has no disposal guidance");
            $this->assertNotEmpty($category->recycling_info, "{$category->slug} has no recycling info");
            $this->assertNotEmpty($category->icon);
            $this->assertGreaterThan(0, $category->wasteItems->count(), "{$category->slug} has no items");
        }

        $hazardous = WasteCategory::where('slug', 'hazardous')->value('safety_notice');
        $this->assertStringContainsString('authorised personnel', $hazardous);
        $this->assertStringContainsString('household waste', $hazardous);
        $this->assertStringContainsString('dismantle', WasteCategory::where('slug', 'e-waste')->value('safety_notice'));
        $this->assertSame(WasteItem::count(), WasteItem::distinct()->count('slug'));
    }

    public function test_reseeding_keeps_admin_edits(): void
    {
        $this->seedCatalogue();
        $plastic = WasteCategory::where('slug', 'plastic')->first();
        $plastic->update(['description' => 'Our own wording', 'recyclable' => Recyclability::Specialized]);
        $plastic->forceFill(['status' => CatalogStatus::Inactive])->save();
        $bottles = WasteItem::where('slug', 'pet-bottles')->first();
        $bottles->update(['estimated_price' => 50, 'description' => 'Edited']);

        $this->seedCatalogue();

        $plastic->refresh();
        $this->assertSame('Our own wording', $plastic->description);
        $this->assertSame(Recyclability::Specialized, $plastic->recyclable);
        $this->assertSame(CatalogStatus::Inactive, $plastic->status);
        $this->assertSame('50.00', $bottles->fresh()->estimated_price);
        $this->assertSame('Edited', $bottles->fresh()->description);
    }

    public function test_legacy_seeded_categories_are_upgraded_in_place(): void
    {
        // As the STEP 05 seeder left them.
        $electronic = WasteCategory::factory()->create([
            'name' => 'Electronic', 'slug' => 'electronic', 'description' => 'Phones, chargers, cables and small electronics.',
            'recyclable' => Recyclability::Yes, 'sort_order' => 60,
        ]);
        $textile = WasteCategory::factory()->create(['name' => 'Textile', 'slug' => 'textile', 'description' => 'Clothes, fabric offcuts and other textiles.']);

        $this->seedCatalogue();

        $electronic->refresh();
        $this->assertSame('e-waste', $electronic->slug);
        $this->assertSame('E-Waste', $electronic->name);
        $this->assertSame(Recyclability::Specialized, $electronic->recyclable);
        $this->assertNotSame('Phones, chargers, cables and small electronics.', $electronic->description);
        $this->assertSame(CatalogStatus::Inactive, $textile->fresh()->status);
        $this->assertSame(10, WasteCategory::count()); // nine + the retired textile, no duplicates
    }
}
