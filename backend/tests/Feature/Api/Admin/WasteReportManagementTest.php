<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\RoleSlug;
use App\Enums\WasteReportStatus;
use App\Models\User;
use App\Models\WasteReport;
use App\Notifications\WasteReportUpdatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** /admin/waste-reports */
class WasteReportManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = $this->userWithRole(RoleSlug::Admin);
    }

    private function report(WasteReportStatus $status = WasteReportStatus::Submitted, array $attributes = []): WasteReport
    {
        return WasteReport::factory()->status($status)->for($this->userWithRole(RoleSlug::Resident))->create($attributes);
    }

    public function test_admins_see_all_reports_with_filters_and_a_summary(): void
    {
        $this->report();
        $this->report(WasteReportStatus::UnderReview, ['priority' => 'high']);
        $dump = WasteReport::factory()->illegalDumping()->create();
        $this->withTokenFor($this->admin);

        $this->getJson('/api/v1/admin/waste-reports')->assertOk()->assertJsonPath('meta.pagination.total', 3)->assertJsonStructure(['data' => [['reporter' => ['name', 'email'], 'next_statuses']]]);
        $this->getJson('/api/v1/admin/waste-reports?report_type=illegal_dumping')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $dump->id);
        $this->getJson('/api/v1/admin/waste-reports?priority=high')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/waste-reports?status=under_review')->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/waste-reports?search={$dump->reference_number}")->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/waste-reports?search={$dump->user->email}")->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/waste-reports?sort=-priority')->assertJsonPath('data.0.priority', 'high');

        $this->getJson('/api/v1/admin/waste-reports/summary')->assertOk()
            ->assertJsonPath('data.total', 3)->assertJsonPath('data.submitted', 2)->assertJsonPath('data.under_review', 1)->assertJsonPath('data.illegal_dumping', 1);
    }

    public function test_non_staff_cannot_use_admin_endpoints(): void
    {
        $report = $this->report();

        foreach ([RoleSlug::Resident, RoleSlug::CollectionAgent, RoleSlug::RecyclingCenterManager] as $role) {
            $this->withTokenFor($this->userWithRole($role));
            $this->getJson('/api/v1/admin/waste-reports')->assertForbidden();
            $this->getJson("/api/v1/admin/waste-reports/{$report->id}")->assertForbidden();
            $this->patchJson("/api/v1/admin/waste-reports/{$report->id}/status", ['status' => 'under_review'])->assertForbidden();
            $this->patchJson("/api/v1/admin/waste-reports/{$report->id}/priority", ['priority' => 'high', 'reason' => 'x x'])->assertForbidden();
            $this->forgetAuthenticatedUser();
        }

        // The reporter can't move their own report either.
        $this->withTokenFor($report->user)->patchJson("/api/v1/admin/waste-reports/{$report->id}/status", ['status' => 'resolved'])->assertForbidden();
        $this->assertSame(WasteReportStatus::Submitted, $report->fresh()->status);
    }

    public function test_the_full_workflow_records_history_and_notifies(): void
    {
        $report = $this->report();
        $agent = $this->userWithRole(RoleSlug::CollectionAgent);
        $this->withTokenFor($this->admin);
        $base = "/api/v1/admin/waste-reports/{$report->id}";

        $this->patchJson("{$base}/status", ['status' => 'under_review'])->assertOk()->assertJsonPath('data.status', 'under_review');
        $this->patchJson("{$base}/status", ['status' => 'verified', 'internal_note' => 'Photo matches the location'])->assertOk();
        $this->assertNotNull($report->fresh()->verified_at);

        // Assigning moves it to Assigned.
        $this->getJson('/api/v1/admin/waste-reports/assignees')->assertOk()->assertJsonFragment(['id' => $agent->id]);
        $this->postJson("{$base}/assign", ['assigned_to' => $agent->id, 'note' => 'Nearest team'])
            ->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.assignee.id', $agent->id);

        $this->patchJson("{$base}/status", ['status' => 'in_progress'])->assertOk();
        $this->patchJson("{$base}/status", ['status' => 'resolved', 'reason' => 'Cleared on Tuesday'])->assertOk();
        $this->patchJson("{$base}/status", ['status' => 'closed'])->assertOk()->assertJsonPath('data.next_statuses', []);
        $this->assertNotNull($report->fresh()->resolved_at);
        $this->assertNotNull($report->fresh()->closed_at);

        $history = $report->statusHistory()->pluck('new_status')->map->value->all();
        $this->assertSame(['under_review', 'verified', 'assigned', 'in_progress', 'resolved', 'closed'], $history);
        $this->assertSame(6, $report->statusHistory()->where('changed_by', $this->admin->id)->count());
        $this->assertDatabaseHas('waste_report_status_histories', ['waste_report_id' => $report->id, 'new_status' => 'verified', 'internal_note' => 'Photo matches the location']);

        // One notification per status, none repeated.
        Notification::assertSentToTimes($report->user, WasteReportUpdatedNotification::class, 6);
        $this->assertSame(6, $report->user->appNotifications()->count());

        // The reporter sees the public reason, not the internal note.
        $this->forgetAuthenticatedUser();
        $response = $this->withTokenFor($report->user)->getJson("/api/v1/waste-reports/{$report->id}")->assertOk();
        $this->assertStringContainsString('Cleared on Tuesday', $response->getContent());
        $this->assertStringNotContainsString('Photo matches the location', $response->getContent());
    }

    public function test_invalid_and_repeated_transitions_are_refused(): void
    {
        $report = $this->report();
        $this->withTokenFor($this->admin);
        $base = "/api/v1/admin/waste-reports/{$report->id}";

        $this->patchJson("{$base}/status", ['status' => 'resolved'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson("{$base}/status", ['status' => 'submitted'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson("{$base}/status", ['status' => 'bogus'])->assertUnprocessable();

        $this->patchJson("{$base}/status", ['status' => 'under_review'])->assertOk();
        // Rejecting needs a reason the reporter will see.
        $this->patchJson("{$base}/status", ['status' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson("{$base}/status", ['status' => 'verified'])->assertOk();
        // Assigned only via the assign endpoint.
        $this->patchJson("{$base}/status", ['status' => 'assigned'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson("{$base}/status", ['status' => 'rejected', 'reason' => 'Duplicate of WR-2026-000001'])->assertOk();
        // Rejected is final.
        $this->patchJson("{$base}/status", ['status' => 'under_review'])->assertUnprocessable();

        Notification::assertSentToTimes($report->user, WasteReportUpdatedNotification::class, 3);
    }

    public function test_steps_back_need_a_reason(): void
    {
        $agent = $this->userWithRole(RoleSlug::CollectionAgent);
        $report = $this->report(WasteReportStatus::Assigned, ['assigned_to' => $agent->id]);
        $this->withTokenFor($this->admin);

        $this->patchJson("/api/v1/admin/waste-reports/{$report->id}/status", ['status' => 'under_review'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson("/api/v1/admin/waste-reports/{$report->id}/status", ['status' => 'under_review', 'reason' => 'Needs a second look'])->assertOk();
    }

    public function test_assignment_rules(): void
    {
        $agent = $this->userWithRole(RoleSlug::CollectionAgent);
        $resident = $this->userWithRole(RoleSlug::Resident);
        $suspended = $this->userWithRole(RoleSlug::CollectionAgent, ['status' => 'suspended']);
        $submitted = $this->report();
        $verified = $this->report(WasteReportStatus::Verified);
        $this->withTokenFor($this->admin);

        $this->postJson("/api/v1/admin/waste-reports/{$submitted->id}/assign", ['assigned_to' => $agent->id])->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        $this->postJson("/api/v1/admin/waste-reports/{$verified->id}/assign", ['assigned_to' => $resident->id])->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        $this->postJson("/api/v1/admin/waste-reports/{$verified->id}/assign", ['assigned_to' => $suspended->id])->assertUnprocessable();
        $this->postJson("/api/v1/admin/waste-reports/{$verified->id}/assign", ['assigned_to' => $agent->id])->assertOk();
        $this->postJson("/api/v1/admin/waste-reports/{$verified->id}/assign", ['assigned_to' => $agent->id])->assertUnprocessable();

        // Reassigning keeps the status and is logged for staff, without notifying the reporter again.
        $other = $this->userWithRole(RoleSlug::CollectionAgent);
        $this->postJson("/api/v1/admin/waste-reports/{$verified->id}/assign", ['assigned_to' => $other->id])->assertOk()->assertJsonPath('data.assignee.id', $other->id);
        $this->assertDatabaseHas('waste_report_status_histories', ['waste_report_id' => $verified->id, 'event' => 'assignment']);
        Notification::assertSentToTimes($verified->user, WasteReportUpdatedNotification::class, 1);
    }

    public function test_priority_changes_are_recorded_with_a_reason(): void
    {
        $report = $this->report();
        $this->withTokenFor($this->admin);
        $url = "/api/v1/admin/waste-reports/{$report->id}/priority";

        $this->patchJson($url, ['priority' => 'high'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson($url, ['priority' => 'urgent', 'reason' => 'Very bad'])->assertUnprocessable()->assertJsonValidationErrors('priority');
        $this->patchJson($url, ['priority' => 'high', 'reason' => 'Near a school'])->assertOk()->assertJsonPath('data.priority', 'high')
            ->assertJsonPath('data.priority_history.0.new_priority', 'high')
            ->assertJsonPath('data.priority_history.0.changed_by.id', $this->admin->id);
        $this->patchJson($url, ['priority' => 'high', 'reason' => 'Again'])->assertUnprocessable();

        $this->assertDatabaseHas('waste_report_priority_histories', ['waste_report_id' => $report->id, 'old_priority' => 'medium', 'new_priority' => 'high', 'reason' => 'Near a school', 'changed_by' => $this->admin->id]);
    }

    public function test_internal_notes_are_staff_only(): void
    {
        $report = $this->report();
        $this->withTokenFor($this->admin)->postJson("/api/v1/admin/waste-reports/{$report->id}/notes", ['note' => 'Called the ward office'])
            ->assertCreated()->assertJsonPath('data.status_history.0.event', 'note');

        $this->forgetAuthenticatedUser();
        $body = $this->withTokenFor($report->user)->getJson("/api/v1/waste-reports/{$report->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString('Called the ward office', $body);
    }
}
