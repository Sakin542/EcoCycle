<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\RoleSlug;
use App\Models\RecyclingTransaction;
use App\Models\SmartBin;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use App\Models\WasteReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** /admin/waste-categories */
class WasteCategoryManagementTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return $this->userWithRole(RoleSlug::Admin);
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Textiles',
            'description' => 'Clothes and fabric.',
            'icon' => 'shirt',
            'unit' => 'kg',
            'recyclable' => 'conditional',
            'biodegradable' => 'depends',
            'disposal_guidance' => 'Keep dry.',
            'points_per_unit' => 6,
        ], $overrides);
    }

    public function test_an_admin_can_create_a_category_and_the_slug_is_generated(): void
    {
        $this->withTokenFor($this->admin())
            ->postJson('/api/v1/admin/waste-categories', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.slug', 'textiles')
            ->assertJsonPath('data.recyclable', 'conditional')
            ->assertJsonPath('data.biodegradable', 'depends')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.items_count', 0);

        $this->getJson('/api/v1/waste-categories/textiles')->assertOk();
    }

    public function test_create_validates_fields(): void
    {
        $this->withTokenFor($this->admin())
            ->postJson('/api/v1/admin/waste-categories', $this->payload([
                'name' => '', 'icon' => 'rocket', 'unit' => 'ton', 'recyclable' => 'maybe', 'slug' => 'Bad Slug', 'status' => 'archived',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'icon', 'unit', 'recyclable', 'slug', 'status']);
    }

    public function test_duplicate_names_and_slugs_are_rejected_including_archived_ones(): void
    {
        WasteCategory::factory()->create(['name' => 'Plastic', 'slug' => 'plastic']);
        WasteCategory::factory()->create(['name' => 'Old', 'slug' => 'old'])->delete();
        $this->withTokenFor($this->admin());

        $this->postJson('/api/v1/admin/waste-categories', $this->payload(['name' => 'Plastic']))
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/admin/waste-categories', $this->payload(['name' => 'Old']))
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/admin/waste-categories', $this->payload(['name' => 'Plastics', 'slug' => 'plastic']))
            ->assertUnprocessable()->assertJsonValidationErrors('slug');
    }

    public function test_an_admin_can_update_a_category_and_its_slug_stays_unless_changed(): void
    {
        $category = WasteCategory::factory()->create(['name' => 'Textiles', 'slug' => 'textiles']);
        $this->withTokenFor($this->admin());

        $this->putJson("/api/v1/admin/waste-categories/{$category->id}", ['name' => 'Textiles & Fabric', 'safety_notice' => 'None'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Textiles & Fabric')
            ->assertJsonPath('data.slug', 'textiles')
            ->assertJsonPath('data.safety_notice', 'None');

        $this->putJson("/api/v1/admin/waste-categories/{$category->id}", ['slug' => 'fabric'])->assertOk()->assertJsonPath('data.slug', 'fabric');
        // Its own name and slug do not count as duplicates.
        $this->putJson("/api/v1/admin/waste-categories/{$category->id}", ['name' => 'Textiles & Fabric', 'slug' => 'fabric'])->assertOk();
    }

    public function test_non_admins_cannot_manage_categories(): void
    {
        $category = WasteCategory::factory()->create();

        foreach ([RoleSlug::Resident, RoleSlug::CollectionAgent, RoleSlug::RecyclingCenterManager] as $role) {
            $this->withTokenFor($this->userWithRole($role));
            $this->getJson('/api/v1/admin/waste-categories')->assertForbidden();
            $this->postJson('/api/v1/admin/waste-categories', $this->payload())->assertForbidden();
            $this->putJson("/api/v1/admin/waste-categories/{$category->id}", ['name' => 'Hacked'])->assertForbidden();
            $this->patchJson("/api/v1/admin/waste-categories/{$category->id}/status", ['status' => 'inactive'])->assertForbidden();
            $this->deleteJson("/api/v1/admin/waste-categories/{$category->id}")->assertForbidden();
            $this->forgetAuthenticatedUser();
        }

        $this->flushHeaders();
        $this->postJson('/api/v1/admin/waste-categories', $this->payload())->assertUnauthorized();
        $this->assertDatabaseMissing('waste_categories', ['name' => 'Textiles']);
        $this->assertDatabaseMissing('waste_categories', ['name' => 'Hacked']);
        $this->assertNotSoftDeleted($category);
    }

    public function test_an_unverified_admin_cannot_manage_categories(): void
    {
        $admin = $this->userWithRole(RoleSlug::Admin, ['email_verified_at' => null]);

        $this->withTokenFor($admin)->postJson('/api/v1/admin/waste-categories', $this->payload())->assertForbidden();
    }

    public function test_status_can_be_changed_and_hides_the_category_publicly(): void
    {
        $category = WasteCategory::factory()->create(['slug' => 'glass']);
        $this->withTokenFor($this->admin());

        $this->patchJson("/api/v1/admin/waste-categories/{$category->id}/status", ['status' => 'inactive'])
            ->assertOk()->assertJsonPath('data.status', 'inactive')->assertJsonPath('message', 'Waste category deactivated');
        $this->getJson('/api/v1/waste-categories/glass')->assertNotFound();

        $this->patchJson("/api/v1/admin/waste-categories/{$category->id}/status", ['status' => 'active'])->assertOk()->assertJsonPath('data.is_active', true);
        $this->getJson('/api/v1/waste-categories/glass')->assertOk();

        $this->patchJson("/api/v1/admin/waste-categories/{$category->id}/status", ['status' => 'gone'])->assertUnprocessable();
    }

    public function test_the_admin_list_filters_by_status_including_archived(): void
    {
        WasteCategory::factory()->create(['name' => 'Active', 'description' => 'Shown']);
        WasteCategory::factory()->inactive()->create(['name' => 'Inactive', 'description' => 'Hidden']);
        WasteCategory::factory()->create(['name' => 'Archived'])->delete();
        $this->withTokenFor($this->admin());

        $this->getJson('/api/v1/admin/waste-categories')->assertOk()->assertJsonPath('meta.pagination.total', 2);
        $this->getJson('/api/v1/admin/waste-categories?status=inactive')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Inactive');
        $this->getJson('/api/v1/admin/waste-categories?status=archived')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Archived');
        $this->getJson('/api/v1/admin/waste-categories?status=all')->assertJsonPath('meta.pagination.total', 3);
        $this->getJson('/api/v1/admin/waste-categories?search=arch&status=all')->assertJsonCount(1, 'data');
    }

    public function test_archiving_keeps_historical_records_and_can_be_restored(): void
    {
        $category = WasteCategory::factory()->create(['slug' => 'metal']);
        $item = WasteItem::factory()->for($category, 'category')->create();
        $report = WasteReport::factory()->create(['waste_category_id' => $category->id]);
        $bin = SmartBin::factory()->create(['waste_category_id' => $category->id]);
        $transaction = RecyclingTransaction::factory()->create(['waste_category_id' => $category->id]);
        $this->withTokenFor($this->admin());

        $this->deleteJson("/api/v1/admin/waste-categories/{$category->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Waste category archived')
            ->assertJsonPath('meta.history.waste_reports', 1)
            ->assertJsonPath('meta.history.smart_bins', 1)
            ->assertJsonPath('meta.history.recycling_transactions', 1);

        // Soft deleted only: the row and every reference survive.
        $this->assertSoftDeleted($category);
        $this->assertSame($category->id, $report->fresh()->waste_category_id);
        $this->assertSame($category->id, $bin->fresh()->waste_category_id);
        $this->assertSame($category->id, $transaction->fresh()->waste_category_id);
        $this->assertNotNull($item->fresh());

        $this->getJson('/api/v1/waste-categories/metal')->assertNotFound();
        $this->getJson("/api/v1/waste-items/{$item->id}")->assertNotFound();
        $this->putJson("/api/v1/admin/waste-categories/{$category->id}", ['name' => 'X'])->assertNotFound();
        $this->getJson("/api/v1/admin/waste-categories/{$category->id}")->assertOk()->assertJsonPath('meta.history.total', 3);

        $this->patchJson("/api/v1/admin/waste-categories/{$category->id}/restore")
            ->assertOk()->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.archived_at', null);
        $this->patchJson("/api/v1/admin/waste-categories/{$category->id}/restore")->assertStatus(409);
    }

    public function test_a_category_image_can_be_uploaded_replaced_and_removed(): void
    {
        Storage::fake('public');
        $this->withTokenFor($this->admin());

        $id = $this->post('/api/v1/admin/waste-categories', $this->payload(['image' => UploadedFile::fake()->image('textiles.png', 200, 200)]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');

        $first = WasteCategory::find($id)->image_path;
        $this->assertStringStartsWith('waste-categories/', $first);
        $this->assertStringEndsWith('.png', $first);
        Storage::disk('public')->assertExists($first);

        $this->post("/api/v1/admin/waste-categories/{$id}", ['_method' => 'PUT', 'image' => UploadedFile::fake()->image('new.jpg', 300, 300)], ['Accept' => 'application/json'])
            ->assertOk();
        $second = WasteCategory::find($id)->image_path;
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        $this->putJson("/api/v1/admin/waste-categories/{$id}", ['remove_image' => true])->assertOk()->assertJsonPath('data.image_url', null);
        Storage::disk('public')->assertMissing($second);
    }

    public function test_invalid_images_are_rejected(): void
    {
        Storage::fake('public');
        $this->withTokenFor($this->admin());

        foreach ([
            UploadedFile::fake()->create('evil.svg', 10, 'image/svg+xml'),
            UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
            UploadedFile::fake()->image('tiny.png', 10, 10),
            UploadedFile::fake()->image('huge.jpg', 300, 300)->size(3000),
        ] as $file) {
            $this->post('/api/v1/admin/waste-categories', $this->payload(['image' => $file]), ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('image');
        }

        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
