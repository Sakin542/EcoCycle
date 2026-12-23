<?php

namespace Tests\Feature\Api;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\CompletionReviewStatus;
use App\Enums\RoleSlug;
use App\Enums\WasteReportStatus;
use App\Models\AuditLog;
use App\Models\CleanupAssignment;
use App\Models\CleanupEvidence;
use App\Models\User;
use App\Models\WasteReport;
use App\Notifications\WasteReportUpdatedNotification;
use App\Notifications\WorkflowUpdateNotification;
use App\Services\WorkflowNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** STEP 09: before/after photos and the completion review. */
class CleanupEvidenceAndCompletionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $collector;

    private WasteReport $report;

    private CleanupAssignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        Notification::fake();
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->collector = $this->userWithRole(RoleSlug::CollectionAgent);
        $this->report = WasteReport::factory()->approved()->for($this->userWithRole(RoleSlug::Resident))->create();

        $id = $this->withTokenFor($this->admin)->postJson('/api/v1/admin/cleanup-assignments', [
            'waste_report_id' => $this->report->id, 'collector_id' => $this->collector->id,
        ])->assertCreated()->json('data.id');
        $this->forgetAuthenticatedUser();
        $this->assignment = CleanupAssignment::findOrFail($id);
    }

    private function upload(string $type, array $files, array $extra = []): TestResponse
    {
        return $this->post("/api/v1/cleanup-assignments/{$this->assignment->id}/evidence", ['image_type' => $type, 'images' => $files] + $extra, ['Accept' => 'application/json']);
    }

    private function start(): void
    {
        $this->patchJson("/api/v1/cleanup-assignments/{$this->assignment->id}/status", ['status' => 'in_progress'])->assertOk();
    }

    public function test_authorized_collector_can_upload_multiple_before_and_after_photos(): void
    {
        $this->withTokenFor($this->collector);

        $this->upload('before', [UploadedFile::fake()->image('b1.jpg', 800, 600), UploadedFile::fake()->image('b2.png', 640, 480)], [
            'description' => 'Pile next to the canal', 'latitude' => 23.81, 'longitude' => 90.41, 'captured_at' => now()->subHour()->toIso8601String(),
        ])->assertCreated()->assertJsonCount(2, 'data')->assertJsonPath('data.0.image_type', 'before')->assertJsonPath('data.0.uploaded_by.id', $this->collector->id);

        // After photos only once the work has started.
        $this->upload('after', [UploadedFile::fake()->image('a.jpg', 800, 600)])->assertUnprocessable()->assertJsonValidationErrors('image_type');

        $this->start();
        $this->upload('before', [UploadedFile::fake()->image('b3.webp', 800, 600)])->assertCreated();
        $this->upload('after', [UploadedFile::fake()->image('a1.jpg', 800, 600), UploadedFile::fake()->image('a2.jpg', 800, 600)])->assertCreated();

        $evidence = CleanupEvidence::where('cleanup_assignment_id', $this->assignment->id)->orderBy('id')->get();
        $this->assertSame(3, $evidence->where('image_type.value', 'before')->count());
        $this->assertSame(2, $evidence->where('image_type.value', 'after')->count());

        foreach ($evidence as $photo) {
            // Stored on the private disk, unique name, original bytes with a matching hash.
            Storage::disk('local')->assertExists($photo->image_path);
            $this->assertMatchesRegularExpression('#^cleanup-evidence/'.$this->assignment->id.'/[0-9a-f-]{36}\.(jpg|png|webp)$#', $photo->image_path);
            $this->assertSame($photo->file_hash, hash('sha256', Storage::disk('local')->get($photo->image_path)));
            $this->assertNotNull($photo->uploaded_at);
        }
        $this->assertSame('23.8100000', (string) $evidence->first()->latitude);

        $this->getJson("/api/v1/cleanup-assignments/{$this->assignment->id}/evidence")->assertOk()
            ->assertJsonCount(3, 'data.before')->assertJsonCount(2, 'data.after');
        $this->getJson("/api/v1/cleanup-assignments/{$this->assignment->id}")->assertOk()
            ->assertJsonCount(3, 'data.evidence.before')->assertJsonPath('data.before_count', 3)->assertJsonPath('data.after_count', 2);
    }

    public function test_invalid_image_uploads_are_rejected(): void
    {
        $this->withTokenFor($this->collector);

        foreach ([
            UploadedFile::fake()->create('evil.svg', 10, 'image/svg+xml'),
            UploadedFile::fake()->create('script.php', 5, 'text/x-php'),
            UploadedFile::fake()->create('fake.jpg', 20, 'text/plain'),
            UploadedFile::fake()->create('doc.gif', 20, 'image/gif'),
            UploadedFile::fake()->image('tiny.jpg', 40, 40),
            UploadedFile::fake()->image('huge.jpg', 800, 600)->size(6000),
        ] as $file) {
            $this->upload('before', [$file])->assertUnprocessable()->assertJsonValidationErrors('images.0');
        }
        $this->upload('sideways', [UploadedFile::fake()->image('x.jpg', 200, 200)])->assertUnprocessable()->assertJsonValidationErrors('image_type');
        $this->upload('before', array_fill(0, 11, UploadedFile::fake()->image('a.jpg', 200, 200)))->assertUnprocessable()->assertJsonValidationErrors('images');

        $this->assertSame(0, CleanupEvidence::count());
        $this->assertSame([], Storage::disk('local')->allFiles('cleanup-evidence'));
    }

    public function test_unauthorized_users_cannot_access_or_add_restricted_evidence(): void
    {
        $this->withTokenFor($this->collector);
        $this->upload('before', [UploadedFile::fake()->image('b1.jpg', 800, 600)])->assertCreated();
        $this->forgetAuthenticatedUser();

        $url = "/api/v1/cleanup-assignments/{$this->assignment->id}/evidence";
        // Another collector: the job doesn't exist for them.
        $this->withTokenFor($this->userWithRole(RoleSlug::CollectionAgent));
        $this->getJson($url)->assertNotFound();
        $this->upload('before', [UploadedFile::fake()->image('x.jpg', 800, 600)])->assertNotFound();
        $this->forgetAuthenticatedUser();

        // The reporter and other residents can't see cleanup evidence.
        $this->withTokenFor($this->report->user)->getJson($url)->assertForbidden();
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->userWithRole(RoleSlug::RecyclingCenterManager))->getJson($url)->assertForbidden();
        $this->forgetAuthenticatedUser();

        // Staff can.
        $this->withTokenFor($this->admin)->getJson($url)->assertOk()->assertJsonCount(1, 'data.before');
        $this->assertSame(1, CleanupEvidence::count());
    }

    public function test_evidence_is_tied_to_its_assignment_and_withdrawing_keeps_an_audit_record(): void
    {
        $other = WasteReport::factory()->approved()->create();
        $otherJob = $this->withTokenFor($this->admin)->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $other->id, 'collector_id' => $this->collector->id])->json('data.id');
        $this->forgetAuthenticatedUser();

        $this->withTokenFor($this->collector);
        $photoId = $this->upload('before', [UploadedFile::fake()->image('b1.jpg', 800, 600)])->assertCreated()->json('data.0.id');
        $this->assertSame($this->assignment->id, CleanupEvidence::find($photoId)->cleanup_assignment_id);

        // The photo can't be reached through another job.
        $this->deleteJson("/api/v1/cleanup-assignments/{$otherJob}/evidence/{$photoId}")->assertNotFound();
        $this->getJson("/api/v1/cleanup-assignments/{$otherJob}/evidence")->assertOk()->assertJsonCount(0, 'data.before');

        $path = CleanupEvidence::find($photoId)->image_path;
        $this->deleteJson("/api/v1/cleanup-assignments/{$this->assignment->id}/evidence/{$photoId}")->assertOk();
        $this->assertSoftDeleted('cleanup_evidences', ['id' => $photoId, 'deleted_by' => $this->collector->id]);
        Storage::disk('local')->assertExists($path); // the original is kept
        $this->assertTrue(AuditLog::where('entity_type', (new CleanupEvidence)->getMorphClass())->where('entity_id', $photoId)->where('action', 'soft_deleted')->exists());
    }

    public function test_completion_requires_after_evidence_and_admin_can_approve_it(): void
    {
        $this->withTokenFor($this->collector);
        $submit = "/api/v1/cleanup-assignments/{$this->assignment->id}/submit-completion";

        // Not started yet.
        $this->postJson($submit)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->start();
        // No after photos.
        $this->postJson($submit, ['completion_notes' => 'All cleared'])->assertUnprocessable()->assertJsonValidationErrors('after_photos');

        $this->upload('after', [UploadedFile::fake()->image('a1.jpg', 800, 600)])->assertCreated();
        $this->postJson($submit, ['completion_notes' => 'All cleared, 6 bags taken'])->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.completion_review.status', 'awaiting_review');

        $this->assignment->refresh();
        $this->assertNotNull($this->assignment->completed_at);
        $this->assertSame('All cleared, 6 bags taken', $this->assignment->completion_notes);
        // The report is NOT resolved by the collector's word or photos alone.
        $this->assertSame(WasteReportStatus::InProgress, $this->report->fresh()->status);
        Notification::assertSentTo($this->admin, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'cleanup_completion_submitted');

        // Photos are frozen once handed in; the collector can't review their own work.
        $this->upload('after', [UploadedFile::fake()->image('late.jpg', 800, 600)])->assertUnprocessable();
        $this->patchJson("/api/v1/admin/cleanup-assignments/{$this->assignment->id}/review-completion", ['decision' => 'approve'])->assertForbidden();
        $this->forgetAuthenticatedUser();

        $this->withTokenFor($this->admin);
        $this->getJson('/api/v1/admin/cleanup-assignments?awaiting_review=1')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->patchJson("/api/v1/admin/cleanup-assignments/{$this->assignment->id}/review-completion", ['decision' => 'approve', 'review_notes' => 'Before/after photos match'])
            ->assertOk()->assertJsonPath('data.completion_review.status', 'completion_approved');

        $this->assertSame(WasteReportStatus::Resolved, $this->report->fresh()->status);
        $this->assertNotNull($this->report->fresh()->resolved_at);
        Notification::assertSentTo($this->report->user, WasteReportUpdatedNotification::class, fn ($n) => $n->status === WasteReportStatus::Resolved);
        Notification::assertSentTo($this->collector, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'cleanup_completion_approved');
        $this->assertDatabaseHas('cleanup_completion_reviews', ['cleanup_assignment_id' => $this->assignment->id, 'status' => 'completion_approved', 'reviewed_by' => $this->admin->id]);

        // A decision is final.
        $this->patchJson("/api/v1/admin/cleanup-assignments/{$this->assignment->id}/review-completion", ['decision' => 'approve'])->assertUnprocessable();
        $this->getJson('/api/v1/admin/waste-reports/verification-stats')->assertJsonPath('data.cleanup_completed', 1);
    }

    public function test_admin_can_request_additional_evidence_and_the_report_waits_for_approval(): void
    {
        $this->withTokenFor($this->collector);
        $this->start();
        $this->upload('after', [UploadedFile::fake()->image('a1.jpg', 800, 600)])->assertCreated();
        $this->postJson("/api/v1/cleanup-assignments/{$this->assignment->id}/submit-completion")->assertOk();
        $this->forgetAuthenticatedUser();

        $review = "/api/v1/admin/cleanup-assignments/{$this->assignment->id}/review-completion";
        $this->withTokenFor($this->admin);
        $this->patchJson($review, ['decision' => 'request_evidence'])->assertUnprocessable()->assertJsonValidationErrors('review_notes');
        $this->patchJson($review, ['decision' => 'request_evidence', 'review_notes' => 'Show the drain too'])->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.completion_review.status', 'evidence_required');
        $this->assertSame(WasteReportStatus::InProgress, $this->report->fresh()->status);
        Notification::assertSentTo($this->collector, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'cleanup_evidence_requested' && $n->reason === 'Show the drain too');
        $this->forgetAuthenticatedUser();

        // The collector adds a photo and resubmits; a new review round is opened.
        $this->withTokenFor($this->collector);
        $this->upload('after', [UploadedFile::fake()->image('drain.jpg', 800, 600)])->assertCreated();
        $this->postJson("/api/v1/cleanup-assignments/{$this->assignment->id}/submit-completion", ['completion_notes' => 'Drain photo added'])->assertOk();
        $this->forgetAuthenticatedUser();

        $this->withTokenFor($this->admin)->patchJson($review, ['decision' => 'reject', 'review_notes' => 'Bags still on site'])->assertOk()
            ->assertJsonPath('data.completion_review.status', 'completion_rejected');
        $this->assertSame(WasteReportStatus::InProgress, $this->report->fresh()->status);
        $this->assertSame(CleanupAssignmentStatus::InProgress, $this->assignment->fresh()->status);

        $statuses = $this->assignment->completionReviews()->pluck('status')->map->value->all();
        $this->assertSame([CompletionReviewStatus::AdditionalEvidenceRequired->value, CompletionReviewStatus::CompletionRejected->value], $statuses);
        Notification::assertNotSentTo($this->report->user, WasteReportUpdatedNotification::class, fn ($n) => $n->status === WasteReportStatus::Resolved);
    }

    public function test_the_same_notification_is_not_sent_twice(): void
    {
        $notifier = app(WorkflowNotifier::class);
        foreach ([1, 2] as $attempt) {
            $notifier->send($this->collector, $this->report, 'cleanup_assigned', 'New cleanup', 'test', '/x', data: ['cleanup_assignment_id' => $this->assignment->id]);
        }

        // One from the assignment in setUp; the two repeats were suppressed.
        $this->assertSame(1, $this->collector->appNotifications()->where('data->event', 'cleanup_assigned')->count());
        Notification::assertSentToTimes($this->collector, WorkflowUpdateNotification::class, 1);
    }
}
