<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\CollectionStatus;
use App\Enums\RoleSlug;
use App\Enums\VerificationStatus;
use App\Models\AuditLog;
use App\Models\CleanupAssignment;
use App\Models\Collection;
use App\Models\Collector;
use App\Models\User;
use App\Models\WasteReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** STEP 11: collector registration, verification, roles, profiles and access. */
class CollectorManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRole(RoleSlug::Admin);
    }

    private function register(User $user, array $data = []): TestResponse
    {
        $response = $this->withTokenFor($this->admin)->postJson('/api/v1/admin/collectors', ['user_id' => $user->id] + $data);
        $this->forgetAuthenticatedUser();

        return $response;
    }

    private function decide(Collector $collector, string $decision, ?string $note = null): TestResponse
    {
        $response = $this->withTokenFor($this->admin)->patchJson("/api/v1/admin/collectors/{$collector->id}/verification", ['decision' => $decision, 'note' => $note]);
        $this->forgetAuthenticatedUser();

        return $response;
    }

    public function test_admin_registers_a_user_as_a_pending_collector_with_a_generated_code(): void
    {
        $alice = $this->userWithRole(RoleSlug::Resident);
        $bob = $this->userWithRole(RoleSlug::Resident);

        $this->withTokenFor($this->admin)->getJson('/api/v1/admin/collectors/candidates')->assertOk()->assertJsonFragment(['id' => $alice->id]);
        $this->forgetAuthenticatedUser();

        $this->register($alice, ['service_area' => 'Mirpur', 'emergency_contact_name' => 'Rahim', 'emergency_contact_phone' => '+8801711000000', 'staff_notes' => 'Has a bicycle'])
            ->assertCreated()
            ->assertJsonPath('data.employee_code', 'EMP-0001')
            ->assertJsonPath('data.verification_status', 'pending')
            ->assertJsonPath('data.availability_status', 'off_duty')
            ->assertJsonPath('data.staff_notes', 'Has a bicycle');
        $this->register($bob)->assertCreated()->assertJsonPath('data.employee_code', 'EMP-0002');

        // Registering does not change roles yet.
        $this->assertFalse($alice->fresh()->hasRole(RoleSlug::CollectionAgent));
        $this->assertTrue(AuditLog::where('entity_type', (new Collector)->getMorphClass())->where('action', 'created')->exists());

        // Already a collector, or a duplicate code.
        $this->register($alice)->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->register($this->userWithRole(RoleSlug::Resident), ['employee_code' => 'EMP-0001'])->assertUnprocessable()->assertJsonValidationErrors('employee_code');
    }

    public function test_only_active_verified_users_below_the_admins_level_can_be_registered(): void
    {
        $this->register($this->userWithRole(RoleSlug::Resident, ['email_verified_at' => null]))->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->register($this->userWithRole(RoleSlug::Resident, ['status' => 'suspended']))->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->register($this->admin)->assertUnprocessable()->assertJsonValidationErrors('user_id'); // yourself
        $this->register($this->userWithRole(RoleSlug::Admin))->assertForbidden();                // a fellow admin (UserPolicy)
        $this->assertSame(0, Collector::count());
    }

    public function test_verifying_gives_the_collector_role_and_rejecting_needs_a_reason_and_removes_it(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $collector = Collector::findOrFail($this->register($user)->json('data.id'));

        $this->decide($collector, 'verified')->assertOk()->assertJsonPath('data.verification_status', 'verified')->assertJsonPath('data.verified_by.id', $this->admin->id);
        $user->refresh();
        $this->assertTrue($user->hasRole(RoleSlug::CollectionAgent));
        $this->assertTrue($user->hasRole(RoleSlug::Resident)); // other roles are kept
        $this->assertTrue($user->appNotifications()->where('data->event', 'collector_verified')->exists());
        $this->decide($collector, 'verified')->assertUnprocessable();

        $this->decide($collector, 'rejected')->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->decide($collector, 'rejected', 'Failed the safety training')->assertOk()->assertJsonPath('data.verification_note', 'Failed the safety training');
        $user->refresh();
        $this->assertFalse($user->hasRole(RoleSlug::CollectionAgent));
        $this->assertTrue($user->hasRole(RoleSlug::Resident));
        $this->assertSame('off_duty', $collector->fresh()->availability_status->value);
        $this->assertTrue($user->appNotifications()->where('data->event', 'collector_rejected')->exists());
    }

    public function test_a_rejected_collector_with_no_other_role_becomes_a_resident(): void
    {
        $collector = Collector::factory()->create(); // factory user has only collection_agent
        $this->forgetAuthenticatedUser();
        $this->decide($collector, 'rejected', 'Left the company')->assertOk();

        $roles = $collector->user->fresh()->roles->pluck('slug')->all();
        $this->assertSame(['resident'], $roles);
    }

    public function test_rejection_is_blocked_while_the_collector_has_open_pickups_or_cleanup_jobs(): void
    {
        $collector = Collector::factory()->create();
        $run = Collection::factory()->create(['collector_id' => $collector->id, 'collection_status' => CollectionStatus::Assigned]);
        $this->forgetAuthenticatedUser();

        $this->decide($collector, 'rejected', 'Leaving')->assertUnprocessable()->assertJsonValidationErrors('decision');

        $run->forceFill(['collection_status' => CollectionStatus::Delivered])->save();
        $job = CleanupAssignment::create([
            'waste_report_id' => WasteReport::factory()->approved()->create()->id, 'collector_id' => $collector->user_id,
            'assigned_by' => $this->admin->id, 'status' => CleanupAssignmentStatus::Assigned, 'priority' => 'medium',
        ]);
        $this->forgetAuthenticatedUser();
        $this->decide($collector, 'rejected', 'Leaving')->assertUnprocessable()->assertJsonValidationErrors('decision');

        $job->forceFill(['status' => CleanupAssignmentStatus::Cancelled])->save();
        $this->decide($collector, 'rejected', 'Leaving')->assertOk();
    }

    public function test_admin_edits_profiles_and_collectors_manage_only_their_own_contact_and_availability(): void
    {
        $collector = Collector::factory()->create(['availability_status' => 'off_duty']);
        $this->forgetAuthenticatedUser();

        $this->withTokenFor($this->admin)->putJson("/api/v1/admin/collectors/{$collector->id}", ['service_area' => 'Uttara', 'staff_notes' => 'Night shifts only', 'joining_date' => '2026-02-01'])
            ->assertOk()->assertJsonPath('data.service_area', 'Uttara');
        $this->getJson('/api/v1/admin/collectors?search=Uttara')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson('/api/v1/admin/collectors?verification_status=pending')->assertJsonPath('meta.pagination.total', 0);
        $this->forgetAuthenticatedUser();

        $this->withTokenFor($collector->user);
        $this->getJson('/api/v1/collector/profile')->assertOk()->assertJsonPath('data.service_area', 'Uttara')->assertJsonMissingPath('data.staff_notes');
        $this->putJson('/api/v1/collector/profile', ['availability_status' => 'available', 'emergency_contact_name' => 'Karim', 'emergency_contact_phone' => '01811000000'])
            ->assertOk()->assertJsonPath('data.availability_status', 'available')->assertJsonPath('data.emergency_contact_name', 'Karim');
        $this->putJson('/api/v1/collector/profile', ['staff_notes' => 'hacked'])->assertUnprocessable()->assertJsonValidationErrors('staff_notes');
        $this->putJson('/api/v1/collector/profile', ['employee_code' => 'EMP-9999'])->assertUnprocessable();
        $this->putJson('/api/v1/collector/profile', ['verification_status' => 'verified'])->assertUnprocessable();
        $this->assertSame('Night shifts only', $collector->fresh()->staff_notes);
    }

    public function test_an_agent_without_a_profile_is_told_to_ask_an_admin(): void
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::CollectionAgent));
        $this->getJson('/api/v1/collector/profile')->assertNotFound()->assertJsonPath('message', fn ($m) => str_contains($m, 'Ask an administrator'));
        $this->getJson('/api/v1/collector/collections')->assertNotFound();
        $this->getJson('/api/v1/collector/stats')->assertNotFound();
    }

    public function test_each_role_reaches_only_its_collector_endpoints(): void
    {
        $collector = Collector::factory()->create();
        $this->forgetAuthenticatedUser();

        foreach ([RoleSlug::Resident, RoleSlug::CollectionAgent, RoleSlug::RecyclingCenterManager] as $role) {
            $this->withTokenFor($this->userWithRole($role));
            $this->getJson('/api/v1/admin/collectors')->assertForbidden();
            $this->postJson('/api/v1/admin/collectors', ['user_id' => 1])->assertForbidden();
            $this->patchJson("/api/v1/admin/collectors/{$collector->id}/verification", ['decision' => 'rejected', 'note' => 'x'])->assertForbidden();
            $this->getJson('/api/v1/admin/collectors/stats')->assertForbidden();
            $this->forgetAuthenticatedUser();
        }
        foreach ([RoleSlug::Resident, RoleSlug::RecyclingCenterManager] as $role) {
            $this->withTokenFor($this->userWithRole($role))->getJson('/api/v1/collector/profile')->assertForbidden();
            $this->forgetAuthenticatedUser();
        }
        $this->assertSame(VerificationStatus::Verified, $collector->fresh()->verification_status);
        $this->withoutToken()->getJson('/api/v1/admin/collectors')->assertUnauthorized();
    }
}
