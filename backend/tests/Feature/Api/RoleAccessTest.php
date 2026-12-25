<?php

namespace Tests\Feature\Api;

use App\Enums\PermissionSlug;
use App\Enums\RoleSlug;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The role matrix from the spec, enforced on the backend. */
class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_role_holds_exactly_its_permissions(): void
    {
        $expected = [
            'super_admin' => array_map(fn ($p) => $p->value, PermissionSlug::cases()),
            'admin' => ['users.view', 'users.manage', 'roles.assign', 'waste-categories.manage', 'waste-reports.manage', 'waste-reports.verify', 'cleanups.manage', 'pickups.manage',
                'recycling-centers.manage', 'reports.view', 'dashboard.view-system', 'profile.manage',
                'vehicles.view', 'vehicles.manage', 'vehicles.reports', 'routes.manage', 'smart-bins.manage', 'smart-bins.update-level',
                'waste-bank.manage', 'material-prices.manage', 'marketplace.moderate', 'organizations.verify', 'marketplace.use', 'reuse.use'],
            'recycling_center_manager' => ['profile.manage', 'recycling-center.manage-own', 'incoming-waste.view',
                'recycling.record', 'processing.update-status', 'recycling-records.view',
                'waste-bank.pay-cash', 'material-prices.suggest', 'marketplace.use', 'reuse.use'],
            'collection_agent' => ['profile.manage', 'pickups.view-assigned', 'collections.update-status',
                'measurements.record', 'evidence.upload', 'routes.view-assigned', 'waste-reports.handle', 'vehicles.log-usage', 'smart-bins.update-level',
                'marketplace.use', 'reuse.use'],
            'resident' => ['profile.manage', 'pickups.create', 'collections.view-own', 'rewards.view-own',
                'impact.view-own', 'feedback.create', 'waste-reports.create', 'smart-bins.report', 'recycling.submit',
                'waste-bank.view-own', 'waste-bank.redeem', 'marketplace.use', 'reuse.use'],
        ];

        foreach ($expected as $slug => $permissions) {
            $actual = Role::where('slug', $slug)->firstOrFail()->permissions->pluck('slug')->sort()->values()->all();
            sort($permissions);
            $this->assertSame($permissions, $actual, "Permissions for {$slug}");
        }
    }

    public function test_only_super_admin_holds_platform_permissions(): void
    {
        foreach (['admins.manage', 'settings.manage', 'analytics.view-platform'] as $permission) {
            $this->assertSame(
                ['super_admin'],
                Role::whereHas('permissions', fn ($q) => $q->where('slug', $permission))->pluck('slug')->all(),
            );
        }
    }

    /**
     * Who reaches which (planned) module. 501 = allowed through to the module,
     * 403 = blocked by role permissions.
     */
    public function test_planned_modules_are_gated_by_role(): void
    {
        // rewards answers 200 since it shows the user's own points; the permission gate is unchanged.
        $matrix = [
            // STEP 17: every signed-in user sees the public center list; records stay restricted.
            // STEP 19: the waste bank (own account), prices (everyone), cash payouts (managers), admin pages.
            'resident' => ['pickup-requests' => 501, 'rewards' => 200, 'feedback' => 501,
                'recycling-centers' => 200, 'recycling-records' => 403, 'waste-bank' => 200, 'material-prices' => 200,
                'recycling-center/redemptions' => 403, 'admin/waste-bank' => 403, 'admin/material-prices' => 403],
            'collection_agent' => ['pickup-requests' => 501, 'rewards' => 403, 'feedback' => 403,
                'recycling-centers' => 200, 'recycling-records' => 403, 'waste-bank' => 403, 'material-prices' => 200,
                'recycling-center/redemptions' => 403, 'admin/waste-bank' => 403, 'admin/material-prices' => 403],
            'recycling_center_manager' => ['pickup-requests' => 403, 'rewards' => 403, 'feedback' => 403,
                'recycling-centers' => 200, 'recycling-records' => 200, 'waste-bank' => 403, 'material-prices' => 200,
                'recycling-center/redemptions' => 200, 'recycling-center/price-suggestions' => 200, 'admin/waste-bank' => 403, 'admin/material-prices' => 403],
            'admin' => ['pickup-requests' => 501, 'rewards' => 200, 'feedback' => 501,
                'recycling-centers' => 200, 'recycling-records' => 200, 'waste-bank' => 403, 'material-prices' => 200,
                'recycling-center/redemptions' => 403, 'admin/waste-bank' => 200, 'admin/material-prices' => 200],
        ];

        foreach ($matrix as $role => $expectations) {
            $this->forgetAuthenticatedUser();
            $this->withTokenFor($this->userWithRole(RoleSlug::from($role)));

            foreach ($expectations as $module => $status) {
                $this->getJson("/api/v1/{$module}")->assertStatus($status);
            }
        }
    }

    public function test_non_admin_roles_cannot_reach_administration(): void
    {
        foreach ([RoleSlug::Resident, RoleSlug::CollectionAgent, RoleSlug::RecyclingCenterManager] as $role) {
            $this->forgetAuthenticatedUser();
            $this->withTokenFor($this->userWithRole($role));

            $this->getJson('/api/v1/users')->assertForbidden();
            $this->getJson('/api/v1/roles')->assertForbidden();
            $this->postJson('/api/v1/admin/waste-categories', ['name' => 'X', 'unit' => 'kg'])->assertForbidden();
        }
    }

    public function test_admins_can_list_roles_with_permissions(): void
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin))
            ->getJson('/api/v1/roles')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.slug', 'super_admin')
            ->assertJsonPath('data.4.slug', 'resident');
    }

    public function test_an_admin_cannot_manage_a_fellow_admin_even_with_the_hierarchy_message(): void
    {
        $admin = $this->userWithRole(RoleSlug::Admin);
        $other = $this->userWithRole(RoleSlug::Admin);

        $this->withTokenFor($admin)->patchJson("/api/v1/users/{$other->id}", ['name' => 'Hijacked'])
            ->assertForbidden()
            ->assertJsonPath('message', 'You can only manage users below your own role.');

        $this->assertNotSame('Hijacked', $other->fresh()->name);
    }

    public function test_a_super_admin_can_manage_administrators(): void
    {
        $superAdmin = $this->userWithRole(RoleSlug::SuperAdmin);
        $admin = $this->userWithRole(RoleSlug::Admin);

        $this->withTokenFor($superAdmin)->patchJson("/api/v1/users/{$admin->id}", ['status' => 'suspended'])->assertOk();
        $this->putJson("/api/v1/users/{$admin->id}/roles", ['roles' => ['resident']])
            ->assertOk()
            ->assertJsonPath('data.role', 'resident');
    }
}
