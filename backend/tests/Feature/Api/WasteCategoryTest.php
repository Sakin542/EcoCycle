<?php

namespace Tests\Feature\Api;

use App\Enums\Biodegradability;
use App\Enums\Recyclability;
use App\Enums\RoleSlug;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Public catalogue: GET /waste-categories, /waste-categories/{slug}, /{slug}/items, /waste-items. */
class WasteCategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_anyone_can_list_active_categories_with_item_counts(): void
    {
        $plastic = WasteCategory::factory()->create(['name' => 'Plastic', 'slug' => 'plastic', 'sort_order' => 1]);
        WasteItem::factory()->count(2)->for($plastic, 'category')->create();
        WasteItem::factory()->inactive()->for($plastic, 'category')->create();
        WasteCategory::factory()->inactive()->create(['name' => 'Retired']);
        WasteCategory::factory()->create(['name' => 'Archived'])->delete();

        $this->getJson('/api/v1/waste-categories')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'plastic')
            ->assertJsonPath('data.0.items_count', 2)
            ->assertJsonPath('data.0.is_active', true)
            ->assertJsonPath('meta.pagination.total', 1);
    }

    public function test_the_list_paginates(): void
    {
        WasteCategory::factory()->count(5)->create();

        $this->getJson('/api/v1/waste-categories?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.pagination.current_page', 2)
            ->assertJsonPath('meta.pagination.last_page', 3);

        $this->getJson('/api/v1/waste-categories?per_page=1000')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_categories_can_be_filtered_by_recyclability_and_biodegradability(): void
    {
        WasteCategory::factory()->create(['name' => 'Paper', 'recyclable' => Recyclability::Yes, 'biodegradable' => Biodegradability::Yes]);
        WasteCategory::factory()->create(['name' => 'E-Waste', 'recyclable' => Recyclability::Specialized]);
        WasteCategory::factory()->create(['name' => 'General Waste', 'recyclable' => Recyclability::No]);

        $this->getJson('/api/v1/waste-categories?recyclable=specialized')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'E-Waste');
        $this->getJson('/api/v1/waste-categories?recyclable=any')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/waste-categories?is_recyclable=false')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'General Waste');
        $this->getJson('/api/v1/waste-categories?biodegradable=yes')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Paper');
        $this->getJson('/api/v1/waste-categories?recyclable=maybe')->assertUnprocessable()->assertJsonValidationErrors('recyclable');
    }

    public function test_search_matches_category_names_and_item_names(): void
    {
        $metal = WasteCategory::factory()->create(['name' => 'Metal', 'description' => 'Cans and scrap']);
        WasteItem::factory()->for($metal, 'category')->create(['name' => 'Copper wire']);
        WasteCategory::factory()->create(['name' => 'Glass', 'description' => 'Bottles']);

        $this->getJson('/api/v1/waste-categories?search=copper')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Metal');
        $this->getJson('/api/v1/waste-categories?search=glass')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Glass');
        // LIKE wildcards are matched literally.
        $this->getJson('/api/v1/waste-categories?search=%25')->assertJsonCount(0, 'data');
    }

    public function test_categories_can_be_sorted(): void
    {
        WasteCategory::factory()->create(['name' => 'Bravo', 'sort_order' => 1]);
        WasteCategory::factory()->create(['name' => 'Alpha', 'sort_order' => 2]);

        $this->getJson('/api/v1/waste-categories')->assertJsonPath('data.0.name', 'Bravo');
        $this->getJson('/api/v1/waste-categories?sort=name')->assertJsonPath('data.0.name', 'Alpha');
        $this->getJson('/api/v1/waste-categories?sort=-name')->assertJsonPath('data.0.name', 'Bravo');
        $this->getJson('/api/v1/waste-categories?sort=password')->assertUnprocessable();
    }

    public function test_category_details_by_slug_include_guidance(): void
    {
        WasteCategory::factory()->create([
            'name' => 'Hazardous', 'slug' => 'hazardous', 'recyclable' => Recyclability::Specialized,
            'disposal_guidance' => 'Keep in original containers.', 'safety_notice' => 'Authorised personnel only.',
        ]);

        $this->getJson('/api/v1/waste-categories/hazardous')
            ->assertOk()
            ->assertJsonPath('data.slug', 'hazardous')
            ->assertJsonPath('data.recyclable', 'specialized')
            ->assertJsonPath('data.recyclable_label', 'Specialised processing only')
            ->assertJsonPath('data.is_recyclable', true)
            ->assertJsonPath('data.disposal_guidance', 'Keep in original containers.')
            ->assertJsonPath('data.safety_notice', 'Authorised personnel only.')
            ->assertJsonPath('data.image_url', null);
    }

    public function test_inactive_archived_and_missing_categories_answer_404_even_for_admins(): void
    {
        WasteCategory::factory()->inactive()->create(['slug' => 'retired']);
        WasteCategory::factory()->create(['slug' => 'archived'])->delete();
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin));

        foreach (['retired', 'archived', 'nope'] as $slug) {
            $this->getJson("/api/v1/waste-categories/{$slug}")->assertNotFound()->assertJsonPath('success', false);
            $this->getJson("/api/v1/waste-categories/{$slug}/items")->assertNotFound();
        }
    }

    public function test_category_items_are_searchable_and_hide_inactive_items(): void
    {
        $plastic = WasteCategory::factory()->create(['slug' => 'plastic']);
        WasteItem::factory()->for($plastic, 'category')->create(['name' => 'PET bottles', 'estimated_price' => 35]);
        WasteItem::factory()->for($plastic, 'category')->create(['name' => 'Plastic bags', 'estimated_price' => null]);
        WasteItem::factory()->inactive()->for($plastic, 'category')->create(['name' => 'Retired item']);
        WasteItem::factory()->create(['name' => 'Elsewhere']);

        $this->getJson('/api/v1/waste-categories/plastic/items')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'PET bottles')
            ->assertJsonPath('data.0.estimated_price', 35)
            ->assertJsonPath('data.0.category.slug', 'plastic')
            ->assertJsonPath('data.1.estimated_price', null);

        $this->getJson('/api/v1/waste-categories/plastic/items?search=bag')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Plastic bags');
    }

    public function test_waste_items_endpoints_only_show_items_in_active_categories(): void
    {
        $visible = WasteItem::factory()->create(['name' => 'Aluminium cans']);
        $hidden = WasteItem::factory()->for(WasteCategory::factory()->inactive(), 'category')->create(['name' => 'Hidden']);
        $inactive = WasteItem::factory()->inactive()->create();

        $this->getJson('/api/v1/waste-items')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $visible->id);
        $this->getJson("/api/v1/waste-items?category={$visible->category->slug}")->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/waste-items?search=cans')->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/waste-items/{$visible->id}")->assertOk()->assertJsonPath('data.name', 'Aluminium cans');
        $this->getJson("/api/v1/waste-items/{$hidden->id}")->assertNotFound();
        $this->getJson("/api/v1/waste-items/{$inactive->id}")->assertNotFound();
    }
}
