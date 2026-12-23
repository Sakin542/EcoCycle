<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\ReportVerificationStatus;
use App\Enums\RoleSlug;
use App\Enums\WasteReportStatus;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteReport;
use App\Notifications\WasteReportUpdatedNotification;
use App\Notifications\WorkflowUpdateNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** STEP 09: /admin/waste-reports/... verification, and the reporter's reply to an evidence request. */
class WasteReportVerificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        Notification::fake();
        $this->admin = $this->userWithRole(RoleSlug::Admin);
    }

    private function report(array $attributes = [], WasteReportStatus $status = WasteReportStatus::Submitted): WasteReport
    {
        return WasteReport::factory()->status($status)->for($this->userWithRole(RoleSlug::Resident))->create($attributes);
    }

    private function url(WasteReport $report, string $action): string
    {
        return "/api/v1/admin/waste-reports/{$report->id}/{$action}";
    }

    public function test_admin_can_review_the_pending_queue_with_filters_and_stats(): void
    {
        $plastic = WasteCategory::factory()->create();
        $pending = $this->report(['title' => 'Overflowing bin at market', 'priority' => 'high', 'waste_category_id' => $plastic->id, 'location_description' => 'Mirpur 10 circle']);
        $this->report(['report_type' => 'illegal_dumping']);
        $this->report([], WasteReportStatus::UnderReview);
        $this->report([], WasteReportStatus::Verified);
        $this->report([], WasteReportStatus::Rejected);
        $this->withTokenFor($this->admin);

        // Open reports only by default: pending, under review, needs more evidence.
        $this->getJson('/api/v1/admin/waste-reports/pending')->assertOk()
            ->assertJsonPath('meta.pagination.total', 3)
            ->assertJsonStructure(['data' => [['reference_number', 'reporter' => ['name'], 'category', 'report_type', 'priority', 'submitted_at', 'verification_status', 'verified_by']]]);
        $this->getJson('/api/v1/admin/waste-reports/pending?scope=all')->assertJsonPath('meta.pagination.total', 5);
        $this->getJson('/api/v1/admin/waste-reports/pending?verification_status=approved')->assertJsonPath('meta.pagination.total', 1);
        $this->getJson("/api/v1/admin/waste-reports/pending?search={$pending->reference_number}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pending->id);
        $this->getJson('/api/v1/admin/waste-reports/pending?search=market')->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/waste-reports/pending?waste_category_id={$plastic->id}")->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/waste-reports/pending?priority=high')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/waste-reports/pending?report_type=illegal_dumping')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/waste-reports/pending?district=Mirpur')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/waste-reports/pending?from='.now()->addDay()->toDateString())->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/waste-reports/pending?verification_status=bogus')->assertUnprocessable();

        $this->getJson('/api/v1/admin/waste-reports/verification-stats')->assertOk()
            ->assertJsonPath('data.total', 5)->assertJsonPath('data.pending', 2)->assertJsonPath('data.under_review', 1)
            ->assertJsonPath('data.approved', 1)->assertJsonPath('data.rejected', 1)->assertJsonPath('data.awaiting_cleanup', 1);
    }

    public function test_authorized_admin_can_approve_a_report_and_the_decision_is_recorded(): void
    {
        $report = $this->report();
        $this->withTokenFor($this->admin);

        $this->getJson($this->url($report, 'verification'))->assertOk()
            ->assertJsonPath('data.verification_status', 'pending')->assertJsonPath('data.verification_actions.approve', true);

        $this->patchJson($this->url($report, 'approve'), ['internal_notes' => 'Photo matches the street view', 'reason' => 'Thanks, confirmed.'])
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'approved')
            ->assertJsonPath('data.status', 'verified')
            ->assertJsonPath('data.verified_by.id', $this->admin->id)
            ->assertJsonPath('data.verification_actions.assign_cleanup', true);

        $report->refresh();
        $this->assertSame(ReportVerificationStatus::Approved, $report->verification_status);
        $this->assertSame($this->admin->id, $report->verified_by);
        $this->assertNotNull($report->verified_at);
        $this->assertSame('Photo matches the street view', $report->verification_notes);

        // The operational status passed through Under review, and the history has one decision row.
        $this->assertSame(['under_review', 'verified'], $report->statusHistory()->pluck('new_status')->map->value->all());
        $this->assertDatabaseHas('waste_report_verification_histories', [
            'waste_report_id' => $report->id, 'admin_id' => $this->admin->id, 'event' => 'decision',
            'old_verification_status' => 'pending', 'new_verification_status' => 'approved', 'internal_notes' => 'Photo matches the street view',
        ]);

        // The reporter is told once ("verified"), not for the silent under-review step.
        Notification::assertSentToTimes($report->user, WasteReportUpdatedNotification::class, 1);
        $this->assertSame(1, $report->user->appNotifications()->count());

        // A decided report can't be approved again.
        $this->patchJson($this->url($report, 'approve'))->assertUnprocessable()->assertJsonValidationErrors('verification_status');
    }

    public function test_authorized_admin_can_reject_and_a_reason_is_required(): void
    {
        $report = $this->report();
        $this->withTokenFor($this->admin);

        $this->patchJson($this->url($report, 'reject'))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson($this->url($report, 'reject'), ['reason' => ''])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame(ReportVerificationStatus::Pending, $report->fresh()->verification_status);

        $this->patchJson($this->url($report, 'reject'), ['reason' => 'The photo shows a private yard, not a public area.', 'internal_notes' => 'Checked twice'])
            ->assertOk()->assertJsonPath('data.verification_status', 'rejected')->assertJsonPath('data.status', 'rejected');

        $report->refresh();
        $this->assertSame('The photo shows a private yard, not a public area.', $report->rejection_reason);
        $this->assertSame($this->admin->id, $report->verified_by);
        $this->assertDatabaseHas('waste_report_verification_histories', ['waste_report_id' => $report->id, 'new_verification_status' => 'rejected', 'decision_reason' => 'The photo shows a private yard, not a public area.']);
        Notification::assertSentTo($report->user, WasteReportUpdatedNotification::class, fn ($n) => $n->reason === 'The photo shows a private yard, not a public area.');

        // The reporter sees the reason but never the internal note.
        $this->forgetAuthenticatedUser();
        $body = $this->withTokenFor($report->user)->getJson("/api/v1/waste-reports/{$report->id}")->assertOk()
            ->assertJsonPath('data.rejection_reason', 'The photo shows a private yard, not a public area.')
            ->getContent();
        $this->assertStringNotContainsString('Checked twice', $body);
    }

    public function test_more_evidence_can_be_requested_and_the_reporter_can_add_it_without_losing_the_original(): void
    {
        $report = $this->report();
        $report->images()->create(['file_path' => 'waste-reports/x/original.jpg', 'mime_type' => 'image/jpeg', 'file_size' => 10, 'uploaded_at' => now()]);
        $this->withTokenFor($this->admin);

        $this->patchJson($this->url($report, 'request-evidence'))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson($this->url($report, 'request-evidence'), ['reason' => 'Please add a wider photo that shows the street sign.'])
            ->assertOk()->assertJsonPath('data.verification_status', 'needs_more_evidence')->assertJsonPath('data.status', 'under_review');
        Notification::assertSentTo($report->user, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'evidence_requested');

        $this->forgetAuthenticatedUser();
        $this->withTokenFor($report->user);
        $this->getJson("/api/v1/waste-reports/{$report->id}")->assertOk()
            ->assertJsonPath('data.can.add_evidence', true)
            ->assertJsonPath('data.can.edit', false)
            ->assertJsonPath('data.evidence_request_reason', 'Please add a wider photo that shows the street sign.');

        // Neither photos nor information: refused.
        $this->postJson("/api/v1/waste-reports/{$report->id}/additional-evidence", [])->assertUnprocessable()->assertJsonValidationErrors('information');
        // Earlier evidence can't be removed while answering.
        $this->deleteJson("/api/v1/waste-reports/{$report->id}/images/{$report->images()->first()->id}")->assertStatus(409);

        $this->post("/api/v1/waste-reports/{$report->id}/additional-evidence", [
            'information' => 'The pile is next to the Road 7 sign.',
            'images' => [UploadedFile::fake()->image('wide.jpg', 800, 600)],
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.verification_status', 'under_review')->assertJsonPath('data.image_count', 2);

        $report->refresh();
        $this->assertSame(ReportVerificationStatus::UnderReview, $report->verification_status);
        $this->assertSame(2, $report->images()->count());
        $this->assertDatabaseHas('waste_report_images', ['waste_report_id' => $report->id, 'file_path' => 'waste-reports/x/original.jpg']);
        $this->assertDatabaseHas('waste_report_verification_histories', ['waste_report_id' => $report->id, 'event' => 'evidence_submitted', 'admin_id' => null]);
        // The admin who asked is told.
        Notification::assertSentTo($this->admin, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'evidence_submitted');

        // Once it is back under review the reporter can't keep adding.
        $this->post("/api/v1/waste-reports/{$report->id}/additional-evidence", ['information' => 'More'], ['Accept' => 'application/json'])->assertStatus(409);
    }

    public function test_evidence_can_be_marked_sufficient_or_insufficient(): void
    {
        $report = $this->report();
        $this->withTokenFor($this->admin);

        $this->patchJson($this->url($report, 'evidence-review'), ['evidence_status' => 'maybe'])->assertUnprocessable();
        $this->patchJson($this->url($report, 'evidence-review'), ['evidence_status' => 'insufficient', 'internal_notes' => 'Too dark'])
            ->assertOk()->assertJsonPath('data.evidence.status', 'insufficient')->assertJsonPath('data.evidence.reviewed_by.id', $this->admin->id);
        $this->assertDatabaseHas('waste_report_verification_histories', ['waste_report_id' => $report->id, 'event' => 'evidence_review', 'internal_notes' => 'Too dark']);
        $this->assertNotNull($report->fresh()->evidence_reviewed_at);
    }

    public function test_residents_and_collectors_cannot_verify_and_staff_cannot_verify_their_own_report(): void
    {
        $report = $this->report();

        foreach ([RoleSlug::Resident, RoleSlug::CollectionAgent, RoleSlug::RecyclingCenterManager] as $role) {
            $this->withTokenFor($this->userWithRole($role));
            $this->getJson('/api/v1/admin/waste-reports/pending')->assertForbidden();
            $this->patchJson($this->url($report, 'approve'))->assertForbidden();
            $this->patchJson($this->url($report, 'reject'), ['reason' => 'Not real at all'])->assertForbidden();
            $this->forgetAuthenticatedUser();
        }

        // The reporter cannot approve their own report.
        $this->withTokenFor($report->user)->patchJson($this->url($report, 'approve'))->assertForbidden();
        $this->forgetAuthenticatedUser();

        // Nor can an admin who submitted it.
        $own = WasteReport::factory()->for($this->admin)->create();
        $this->withTokenFor($this->admin)->patchJson($this->url($own, 'approve'))->assertForbidden();

        $this->assertSame(ReportVerificationStatus::Pending, $report->fresh()->verification_status);
        $this->assertSame(ReportVerificationStatus::Pending, $own->fresh()->verification_status);
        $this->assertDatabaseCount('waste_report_verification_histories', 0);
    }

    public function test_the_legacy_status_endpoint_keeps_verification_in_step(): void
    {
        $report = $this->report();
        $this->withTokenFor($this->admin);
        $base = "/api/v1/admin/waste-reports/{$report->id}/status";

        $this->patchJson($base, ['status' => 'under_review'])->assertOk();
        $this->assertSame(ReportVerificationStatus::UnderReview, $report->fresh()->verification_status);

        $this->patchJson($base, ['status' => 'verified'])->assertOk();
        $this->assertSame(ReportVerificationStatus::Approved, $report->fresh()->verification_status);
        $this->assertSame(2, $report->verificationHistory()->count());
    }
}
