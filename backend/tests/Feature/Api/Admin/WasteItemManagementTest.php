<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\RoleSlug;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use App\Models\WasteTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** /admin/waste-items */
class WasteItemManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_can_create_an_item_with_a_generated_slug(): void
    {
        $plastic = WasteCategory::factory()->create(['slug' => 'plastic']);
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin));

        $this->postJson('/api/v1/admin/waste-items', ['waste_category_id' => $plastic->id, 'name' => 'PET bottles', 'estimated_price' => 35])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'pet-bottles')
            ->assertJsonPath('data.estimated_price', 35)
            ->assertJsonPath('data.category.slug', 'plastic')
            ->assertJsonPath('data.status', 'active');

        // Same name in another category: allowed, the slug gets the category prefix.
        $other = WasteCategory::factory()->create(['slug' => 'recycled']);
        $this->postJson('/api/v1/admin/waste-items', ['waste_category_id' => $other->id, 'name' => 'PET bottles'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'recycled-pet-bottles')
            ->assertJsonPath('data.estimated_price', null);
    }

    public function test_item_validation(): void
    {
        $category = WasteCategory::factory()->create();
        WasteItem::factory()->for($category, 'category')->create(['name' => 'Cans', 'slug' => 'cans']);
        $archived = WasteCategory::factory()->create();
        $archived->delete();
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin));

        $this->postJson('/api/v1/admin/waste-items', ['waste_category_id' => 999999, 'name' => 'Orphan'])
            ->assertUnprocessable()->assertJsonValidationErrors('waste_category_id');
        $this->postJson('/api/v1/admin/waste-items', ['waste_category_id' => $archived->id, 'name' => 'Orphan'])
            ->assertUnprocessable()->assertJsonValidationErrors('waste_category_id');
        $this->postJson('/api/v1/admin/waste-items', ['waste_category_id' => $category->id, 'name' => 'Cans'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/admin/waste-items', ['waste_category_id' => $category->id, 'name' => 'Tins', 'slug' => 'cans', 'estimated_price' => -1, 'unit' => 'ton'])
            ->assertUnprocessable()->assertJsonValidationErrors(['slug', 'estimated_price', 'unit']);
    }

    public function test_an_admin_can_update_move_and_change_status_of_an_item(): void
    {
        $item = WasteItem::factory()->create(['name' => 'Cans']);
        $target = WasteCategory::factory()->create();
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin));

        $this->putJson("/api/v1/admin/waste-items/{$item->id}", ['name' => 'Tin cans', 'waste_category_id' => $target->id, 'estimated_price' => null])
            ->assertOk()
            ->assertJsonPath('data.name', 'Tin cans')
            ->assertJsonPath('data.waste_category_id', $target->id)
            ->assertJsonPath('data.estimated_price', null);

        $this->patchJson("/api/v1/admin/waste-items/{$item->id}/status", ['status' => 'inactive'])->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson("/api/v1/waste-items/{$item->id}")->assertNotFound();
    }

    public function test_the_admin_item_list_searches_and_filters(): void
    {
        $category = WasteCategory::factory()->inactive()->create();
        WasteItem::factory()->for($category, 'category')->create(['name' => 'Copper wire']);
        WasteItem::factory()->inactive()->create(['name' => 'Copper pipe']);
        WasteItem::factory()->create(['name' => 'Glass jar']);
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin));

        // Admins also see inactive items and items in inactive categories.
        $this->getJson('/api/v1/admin/waste-items?search=copper')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/waste-items?search=copper&status=active')->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/waste-items?waste_category_id={$category->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Copper wire');
    }

    public function test_archiving_an_item_keeps_its_transactions(): void
    {
        $item = WasteItem::factory()->create();
        $transaction = WasteTransaction::factory()->create(['waste_category_id' => $item->waste_category_id, 'waste_item_id' => $item->id]);
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin));

        $this->deleteJson("/api/v1/admin/waste-items/{$item->id}")->assertOk()->assertJsonPath('message', 'Waste item archived');

        $this->assertSoftDeleted($item);
        $this->assertSame($item->id, $transaction->fresh()->waste_item_id);
        $this->getJson('/api/v1/admin/waste-items?status=archived')->assertJsonCount(1, 'data');

        $this->patchJson("/api/v1/admin/waste-items/{$item->id}/restore")->assertOk()->assertJsonPath('data.archived_at', null);
    }

    public function test_residents_cannot_manage_items(): void
    {
        $item = WasteItem::factory()->create();
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident));

        $this->postJson('/api/v1/admin/waste-items', ['waste_category_id' => $item->waste_category_id, 'name' => 'New'])->assertForbidden();
        $this->putJson("/api/v1/admin/waste-items/{$item->id}", ['name' => 'Hacked'])->assertForbidden();
        $this->deleteJson("/api/v1/admin/waste-items/{$item->id}")->assertForbidden();
        $this->assertNotSoftDeleted($item);
    }

    public function test_an_item_image_is_stored_under_waste_items(): void
    {
        Storage::fake('public');
        $category = WasteCategory::factory()->create();

        $this->withTokenFor($this->userWithRole(RoleSlug::Admin))
            ->post('/api/v1/admin/waste-items', [
                'waste_category_id' => $category->id, 'name' => 'Laptops', 'is_recyclable' => '1',
                'image' => UploadedFile::fake()->image('laptop.webp', 128, 128),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.is_recyclable', true);

        $path = WasteItem::where('name', 'Laptops')->value('image_path');
        $this->assertStringStartsWith('waste-items/', $path);
        Storage::disk('public')->assertExists($path);
    }
}
