<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Models\WasteCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WasteCategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_residents_see_only_active_categories(): void
    {
        WasteCategory::factory()->create(['name' => 'Plastic', 'sort_order' => 1]);
        WasteCategory::factory()->inactive()->create(['name' => 'Retired']);

        $this->withTokenFor($this->userWithRole(RoleSlug::Resident))
            ->getJson('/api/v1/waste-categories?include_inactive=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Plastic');
    }

    public function test_residents_get_404_for_an_inactive_category(): void
    {
        $retired = WasteCategory::factory()->inactive()->create();

        $this->withTokenFor($this->userWithRole(RoleSlug::Resident))
            ->getJson("/api/v1/waste-categories/{$retired->id}")
            ->assertNotFound();
    }

    public function test_admins_can_include_inactive_categories_and_filter(): void
    {
        WasteCategory::factory()->create(['name' => 'Plastic', 'is_recyclable' => true]);
        WasteCategory::factory()->create(['name' => 'General', 'is_recyclable' => false]);
        WasteCategory::factory()->inactive()->create(['name' => 'Retired']);

        $this->withTokenFor($this->userWithRole(RoleSlug::Admin))
            ->getJson('/api/v1/waste-categories?include_inactive=true')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 3);

        $this->getJson('/api/v1/waste-categories?is_recyclable=false')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'General');
    }

    public function test_a_resident_cannot_create_a_category(): void
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident))
            ->postJson('/api/v1/waste-categories', ['name' => 'Textiles', 'unit' => 'kg'])
            ->assertForbidden();

        $this->assertDatabaseMissing('waste_categories', ['name' => 'Textiles']);
    }

    public function test_an_admin_can_create_update_and_delete_a_category(): void
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin));

        $id = $this->postJson('/api/v1/waste-categories', [
            'name' => 'Textiles',
            'unit' => 'kg',
            'points_per_unit' => 3.5,
            'description' => 'Clothes and fabric.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'textiles')
            ->assertJsonPath('data.points_per_unit', 3.5)
            ->assertJsonPath('data.is_active', true)
            ->json('data.id');

        $this->patchJson("/api/v1/waste-categories/{$id}", ['name' => 'Textiles & Fabric', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.slug', 'textiles-fabric')
            ->assertJsonPath('data.is_active', false);

        $this->deleteJson("/api/v1/waste-categories/{$id}")->assertOk();
        $this->assertSoftDeleted('waste_categories', ['id' => $id]);
        $this->getJson("/api/v1/waste-categories/{$id}")->assertNotFound();
    }

    public function test_category_validation(): void
    {
        WasteCategory::factory()->create(['name' => 'Plastic']);

        $this->withTokenFor($this->userWithRole(RoleSlug::Admin))
            ->postJson('/api/v1/waste-categories', ['name' => 'Plastic', 'unit' => 'tonnes', 'points_per_unit' => -1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'unit', 'points_per_unit']);
    }
}
