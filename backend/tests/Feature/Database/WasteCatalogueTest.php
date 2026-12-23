<?php

namespace Tests\Feature\Database;

use App\Enums\Biodegradability;
use App\Models\SmartBin;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WasteCatalogueTest extends TestCase
{
    use RefreshDatabase;

    public function test_categories_and_items_are_linked_both_ways(): void
    {
        $category = WasteCategory::factory()->create(['biodegradable' => Biodegradability::Yes, 'icon' => 'leaf']);
        $item = WasteItem::factory()->for($category, 'category')->create(['estimated_price' => 35]);

        $this->assertTrue($category->wasteItems->contains($item));
        $this->assertTrue($item->category->is($category));
        $this->assertSame('35.00', $item->estimated_price);
        $this->assertSame(Biodegradability::Yes, $category->fresh()->biodegradable);
    }

    public function test_item_names_are_unique_within_a_category(): void
    {
        $category = WasteCategory::factory()->create();
        WasteItem::factory()->for($category, 'category')->create(['name' => 'PET bottles']);
        WasteItem::factory()->create(['name' => 'PET bottles']); // another category: fine

        $this->expectException(UniqueConstraintViolationException::class);
        WasteItem::factory()->for($category, 'category')->create(['name' => 'PET bottles']);
    }

    public function test_a_category_in_use_cannot_be_hard_deleted(): void
    {
        $category = WasteCategory::factory()->create();
        WasteItem::factory()->for($category, 'category')->create();

        $this->expectException(QueryException::class);
        $category->forceDelete();
    }

    public function test_smart_bin_readings_update_the_latest_values_and_mark_full_bins(): void
    {
        $bin = SmartBin::factory()->create(['current_fill_percentage' => 10]);

        $bin->recordReading(55, 80);
        $this->assertSame(55, $bin->fresh()->current_fill_percentage);

        $bin->recordReading(100, 79);
        $this->assertSame('full', $bin->fresh()->status->value);
        $this->assertSame(2, $bin->readings()->count());
        $this->assertTrue(SmartBin::needsEmptying()->get()->contains($bin));
    }
}
