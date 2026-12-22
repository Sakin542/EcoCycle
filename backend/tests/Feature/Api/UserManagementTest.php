<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_resident_cannot_list_users(): void
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident))
            ->getJson('/api/v1/users')
            ->assertForbidden()
            ->assertExactJson(['success' => false, 'message' => 'You are not allowed to perform this action.']);
    }

    public function test_an_admin_can_list_users_with_pagination_filters_and_sorting(): void
    {
        $admin = $this->userWithRole(RoleSlug::Admin, ['name' => 'Admin One']);
        $this->userWithRole(RoleSlug::CollectionAgent, ['name' => 'Agent Zed']);
        $this->userWithRole(RoleSlug::Resident, ['name' => 'Resident Bo']);
        User::factory()->suspended()->withRole(RoleSlug::Resident)->create(['name' => 'Resident Cy']);

        $this->withTokenFor($admin)->getJson('/api/v1/users?per_page=2&sort=name')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Admin One')
            ->assertJsonPath('meta.pagination.total', 4)
            ->assertJsonPath('meta.pagination.last_page', 2);

        $this->getJson('/api/v1/users?role=resident&status=active')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Resident Bo');

        $this->getJson('/api/v1/users?search=agent')
            ->assertOk()
            ->assertJsonPath('data.0.role', 'collection_agent');
    }

    public function test_list_filters_are_validated(): void
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin))
            ->getJson('/api/v1/users?sort=password&per_page=1000&role=wizard')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sort', 'per_page', 'role']);
    }

    public function test_unknown_user_returns_a_json_404(): void
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin))
            ->getJson('/api/v1/users/999999')
            ->assertNotFound()
            ->assertExactJson(['success' => false, 'message' => 'The requested resource was not found.']);
    }

    public function test_an_admin_can_assign_operational_roles(): void
    {
        $admin = $this->userWithRole(RoleSlug::Admin);
        $user = $this->userWithRole(RoleSlug::Resident);

        $this->withTokenFor($admin)->putJson("/api/v1/users/{$user->id}/roles", ['roles' => ['collection_agent']])
            ->assertOk()
            ->assertJsonPath('data.role', 'collection_agent');

        $this->assertTrue($user->fresh()->hasRole(RoleSlug::CollectionAgent));
        $this->assertFalse($user->fresh()->hasRole(RoleSlug::Resident));
    }

    public function test_an_admin_cannot_grant_admin_or_super_admin(): void
    {
        $admin = $this->userWithRole(RoleSlug::Admin);
        $user = $this->userWithRole(RoleSlug::Resident);

        foreach (['admin', 'super_admin'] as $role) {
            $this->withTokenFor($admin)->putJson("/api/v1/users/{$user->id}/roles", ['roles' => [$role]])
                ->assertForbidden();
        }

        $this->assertTrue($user->fresh()->hasRole(RoleSlug::Resident));
    }

    public function test_an_admin_cannot_manage_another_admin_or_a_super_admin(): void
    {
        $admin = $this->userWithRole(RoleSlug::Admin);
        $otherAdmin = $this->userWithRole(RoleSlug::Admin);
        $superAdmin = $this->userWithRole(RoleSlug::SuperAdmin);

        $this->withTokenFor($admin)->patchJson("/api/v1/users/{$otherAdmin->id}", ['status' => 'suspended'])->assertForbidden();
        $this->patchJson("/api/v1/users/{$superAdmin->id}", ['status' => 'suspended'])->assertForbidden();
    }

    public function test_nobody_can_change_their_own_roles_or_status(): void
    {
        $superAdmin = $this->userWithRole(RoleSlug::SuperAdmin);

        $this->withTokenFor($superAdmin)->putJson("/api/v1/users/{$superAdmin->id}/roles", ['roles' => ['resident']])->assertForbidden();
        $this->patchJson("/api/v1/users/{$superAdmin->id}", ['status' => 'suspended'])->assertForbidden();
        $this->assertTrue($superAdmin->fresh()->isSuperAdmin());
    }

    public function test_a_super_admin_can_promote_a_user_to_admin(): void
    {
        $superAdmin = $this->userWithRole(RoleSlug::SuperAdmin);
        $user = $this->userWithRole(RoleSlug::Resident);

        $this->withTokenFor($superAdmin)->putJson("/api/v1/users/{$user->id}/roles", ['roles' => ['admin']])
            ->assertOk()
            ->assertJsonPath('data.role', 'admin');
    }

    public function test_suspending_a_user_revokes_their_tokens(): void
    {
        $admin = $this->userWithRole(RoleSlug::Admin);
        $user = $this->userWithRole(RoleSlug::Resident);
        $userToken = $user->createToken('phone')->plainTextToken;

        $this->withTokenFor($admin)->patchJson("/api/v1/users/{$user->id}", ['status' => 'suspended', 'name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.name', 'Renamed');

        $this->assertSame(UserStatus::Suspended, $user->fresh()->status);
        $this->assertSame(0, $user->tokens()->count());

        $this->forgetAuthenticatedUser();
        $this->withToken($userToken)->getJson('/api/v1/auth/user')->assertUnauthorized();
    }
}
