<?php

namespace Tests\Feature\Api;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\RoleSlug;
use App\Enums\WasteReportStatus;
use App\Models\AuditLog;
use App\Models\CleanupAssignment;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WasteReport;
use App\Notifications\WasteReportUpdatedNotification;
use App\Notifications\WorkflowUpdateNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** STEP 09: cleanup assignment, scheduling, reassignment and status changes. */
class CleanupAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $collector;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        Notification::fake();
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->collector = $this->userWithRole(RoleSlug::CollectionAgent);
    }

    private function approvedReport(array $attributes = []): WasteReport
    {
        return WasteReport::factory()->approved()->for($this->userWithRole(RoleSlug::Resident))->create($attributes);
    }

    private function createAssignment(WasteReport $report, array $data = []): CleanupAssignment
    {
        $id = $this->withTokenFor($this->admin)->postJson('/api/v1/admin/cleanup-assignments', $data + [
            'waste_report_id' => $report->id, 'collector_id' => $this->collector->id,
        ])->assertCreated()->json('data.id');
        $this->forgetAuthenticatedUser();

        return CleanupAssignment::findOrFail($id);
    }

    public function test_approved_reports_can_receive_a_cleanup_assignment(): void
    {
        $report = $this->approvedReport(['priority' => 'high']);
        $vehicle = Vehicle::factory()->create(['current_status' => 'available']);
        $this->withTokenFor($this->admin);

        $this->getJson('/api/v1/admin/cleanup-assignments/options')->assertOk()
            ->assertJsonFragment(['id' => $report->id, 'reference_number' => $report->reference_number])
            ->assertJsonFragment(['id' => $this->collector->id, 'name' => $this->collector->name])
            ->assertJsonFragment(['id' => $vehicle->id]);

        $at = now()->addDays(2)->setTime(9, 0);
        $this->postJson('/api/v1/admin/cleanup-assignments', [
            'waste_report_id' => $report->id,
            'collector_id' => $this->collector->id,
            'vehicle_id' => $vehicle->id,
            'scheduled_at' => $at->toIso8601String(),
            'instructions' => 'Bring gloves; the pile includes broken glass.',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.priority', 'high')
            ->assertJsonPath('data.collector.id', $this->collector->id)
            ->assertJsonPath('data.vehicle.id', $vehicle->id)
            ->assertJsonPath('data.report.reference_number', $report->reference_number)
            ->assertJsonMissingPath('data.report.reporter');

        $report->refresh();
        $this->assertSame(WasteReportStatus::Assigned, $report->status);
        $this->assertSame($this->collector->id, $report->assigned_to);
        // The reporter hears "assigned"; the collector gets the job.
        Notification::assertSentTo($report->user, WasteReportUpdatedNotification::class, fn ($n) => $n->status === WasteReportStatus::Assigned);
        Notification::assertSentTo($this->collector, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'cleanup_assigned');

        // One active job per report.
        $this->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $report->id, 'collector_id' => $this->collector->id])
            ->assertUnprocessable()->assertJsonValidationErrors('waste_report_id');
        $this->assertSame(1, CleanupAssignment::count());

        $this->getJson('/api/v1/admin/cleanup-assignments')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson('/api/v1/admin/cleanup-assignments?status=cancelled')->assertJsonPath('meta.pagination.total', 0);
    }

    public function test_unapproved_reports_cannot_be_assigned(): void
    {
        $this->withTokenFor($this->admin);

        foreach ([WasteReportStatus::Submitted, WasteReportStatus::UnderReview, WasteReportStatus::Rejected] as $status) {
            $report = WasteReport::factory()->status($status)->create();
            $this->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $report->id, 'collector_id' => $this->collector->id])
                ->assertUnprocessable()->assertJsonValidationErrors('waste_report_id');
        }
        $this->assertSame(0, CleanupAssignment::count());
    }

    public function test_only_authorized_collectors_and_usable_vehicles_can_be_assigned(): void
    {
        $report = $this->approvedReport();
        $this->withTokenFor($this->admin);

        $resident = $this->userWithRole(RoleSlug::Resident);
        $suspended = $this->userWithRole(RoleSlug::CollectionAgent, ['status' => 'suspended']);
        foreach ([$resident, $suspended, $this->admin] as $user) {
            $this->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $report->id, 'collector_id' => $user->id])
                ->assertUnprocessable()->assertJsonValidationErrors('collector_id');
        }

        $broken = Vehicle::factory()->create(['current_status' => 'maintenance']);
        $this->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $report->id, 'collector_id' => $this->collector->id, 'vehicle_id' => $broken->id])
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $this->assertSame(0, CleanupAssignment::count());

        // Non-staff can't reach the admin endpoints at all.
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->collector)->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $report->id, 'collector_id' => $this->collector->id])->assertForbidden();
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($resident)->getJson('/api/v1/admin/cleanup-assignments')->assertForbidden();
    }

    public function test_pending_jobs_can_be_assigned_later_and_reassignment_keeps_history(): void
    {
        $report = $this->approvedReport();
        $other = $this->userWithRole(RoleSlug::CollectionAgent);
        $this->withTokenFor($this->admin);

        $id = $this->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $report->id])
            ->assertCreated()->assertJsonPath('data.status', 'pending_assignment')->json('data.id');
        $this->assertSame(WasteReportStatus::Verified, $report->fresh()->status);

        $this->patchJson("/api/v1/admin/cleanup-assignments/{$id}/assign", ['collector_id' => $this->collector->id])
            ->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.id', $id);
        $this->patchJson("/api/v1/admin/cleanup-assignments/{$id}/assign", ['collector_id' => $this->collector->id])
            ->assertUnprocessable()->assertJsonValidationErrors('collector_id');

        $newId = $this->patchJson("/api/v1/admin/cleanup-assignments/{$id}/assign", ['collector_id' => $other->id, 'note' => 'Closer to the site'])
            ->assertOk()->assertJsonPath('data.collector.id', $other->id)->assertJsonPath('data.reassigned_from_id', $id)->json('data.id');

        $this->assertSame(CleanupAssignmentStatus::Reassigned, CleanupAssignment::find($id)->status);
        $this->assertSame(CleanupAssignmentStatus::Assigned, CleanupAssignment::find($newId)->status);
        $this->assertSame($other->id, $report->fresh()->assigned_to);

        // History: both rows remain, every change audited, and the report's history notes it.
        $this->assertSame(2, CleanupAssignment::where('waste_report_id', $report->id)->count());
        $this->assertTrue(AuditLog::where('entity_type', (new CleanupAssignment)->getMorphClass())->where('entity_id', $id)->where('action', 'updated')->exists());
        $this->assertDatabaseHas('waste_report_status_histories', ['waste_report_id' => $report->id, 'event' => 'assignment']);

        // The old collector no longer sees the job; the new one does.
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->collector)->getJson("/api/v1/cleanup-assignments/{$id}")->assertNotFound();
        $this->withTokenFor($this->collector)->getJson('/api/v1/cleanup-assignments')->assertOk()->assertJsonPath('meta.pagination.total', 0);
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($other)->getJson('/api/v1/cleanup-assignments')->assertOk()->assertJsonPath('data.0.id', $newId);
        Notification::assertSentTo($other, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'cleanup_assigned');
    }

    public function test_status_transitions_are_validated(): void
    {
        $report = $this->approvedReport();
        $assignment = $this->createAssignment($report);
        $url = "/api/v1/cleanup-assignments/{$assignment->id}/status";

        // Collectors can't schedule, cancel or complete through status.
        $this->withTokenFor($this->collector);
        $this->patchJson($url, ['status' => 'cancelled', 'reason' => 'Busy'])->assertForbidden();
        $this->patchJson($url, ['status' => 'completed'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson($url, ['status' => 'bogus'])->assertUnprocessable();
        $this->forgetAuthenticatedUser();

        // Staff schedule, then reschedule (collector told both times, reporter on the reschedule).
        $this->withTokenFor($this->admin);
        $this->patchJson($url, ['status' => 'scheduled'])->assertUnprocessable()->assertJsonValidationErrors('scheduled_at');
        $this->patchJson($url, ['status' => 'scheduled', 'scheduled_at' => now()->subDay()->toIso8601String()])->assertUnprocessable()->assertJsonValidationErrors('scheduled_at');
        $this->patchJson($url, ['status' => 'scheduled', 'scheduled_at' => now()->addDay()->toIso8601String()])->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->patchJson($url, ['status' => 'scheduled', 'scheduled_at' => now()->addDays(3)->toIso8601String()])->assertOk();
        Notification::assertSentTo($this->collector, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'cleanup_rescheduled');
        $this->assertTrue($report->user->appNotifications()->where('data->event', 'cleanup_rescheduled')->exists());
        $this->forgetAuthenticatedUser();

        // The collector starts the job: the report moves to in progress and the reporter is told.
        $this->withTokenFor($this->collector)->patchJson($url, ['status' => 'in_progress'])->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.can.submit_completion', true);
        $this->assertNotNull($assignment->fresh()->started_at);
        $this->assertSame(WasteReportStatus::InProgress, $report->fresh()->status);
        Notification::assertSentTo($report->user, WasteReportUpdatedNotification::class, fn ($n) => $n->status === WasteReportStatus::InProgress);
        // Can't start twice or go back to scheduled.
        $this->patchJson($url, ['status' => 'in_progress'])->assertUnprocessable();
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->admin)->patchJson($url, ['status' => 'scheduled', 'scheduled_at' => now()->addDay()->toIso8601String()])->assertUnprocessable();

        // Cancelling needs a reason and returns the report to Verified for a new job.
        $this->patchJson($url, ['status' => 'cancelled'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson($url, ['status' => 'cancelled', 'reason' => 'Site flooded'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $report->refresh();
        $this->assertSame(WasteReportStatus::Verified, $report->status);
        $this->assertNull($report->assigned_to);
        $this->patchJson($url, ['status' => 'in_progress'])->assertUnprocessable(); // a cancelled job is final
        $this->getJson("/api/v1/admin/cleanup-assignments/{$assignment->id}")->assertOk()->assertJsonPath('data.cancellation_reason', 'Site flooded');

        // A new job can now be created for the same report.
        $this->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $report->id, 'collector_id' => $this->collector->id])->assertCreated();
    }

    public function test_collectors_only_see_their_own_jobs(): void
    {
        $assignment = $this->createAssignment($this->approvedReport());
        $stranger = $this->userWithRole(RoleSlug::CollectionAgent);

        $this->withTokenFor($stranger);
        $this->getJson("/api/v1/cleanup-assignments/{$assignment->id}")->assertNotFound();
        $this->patchJson("/api/v1/cleanup-assignments/{$assignment->id}/status", ['status' => 'in_progress'])->assertNotFound();
        $this->forgetAuthenticatedUser();

        $this->withTokenFor($this->userWithRole(RoleSlug::Resident))->getJson("/api/v1/cleanup-assignments/{$assignment->id}")->assertForbidden();
        $this->forgetAuthenticatedUser();

        $this->withTokenFor($this->collector)->getJson("/api/v1/cleanup-assignments/{$assignment->id}")->assertOk()
            ->assertJsonPath('data.can.start', true)->assertJsonPath('data.can.cancel', false);
    }
}
