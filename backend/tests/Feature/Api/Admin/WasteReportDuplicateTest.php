<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\DuplicateReviewStatus;
use App\Enums\ReportVerificationStatus;
use App\Enums\RoleSlug;
use App\Enums\WasteReportStatus;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteReport;
use App\Models\WasteReportDuplicate;
use App\Notifications\WorkflowUpdateNotification;
use App\Services\DuplicateDetectionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** STEP 09: duplicate suggestions and their review. */
class WasteReportDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private WasteCategory $plastic;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        Notification::fake();
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->plastic = WasteCategory::factory()->create();
    }

    /** Dhanmondi Lake, Road 8 bridge. */
    private function report(array $attributes = []): WasteReport
    {
        return WasteReport::factory()->for($this->userWithRole(RoleSlug::Resident))->create($attributes + [
            'title' => 'Plastic bottles dumped by the lake',
            'description' => 'Heaps of plastic bottles and bags dumped along the lake path near the bridge.',
            'waste_category_id' => $this->plastic->id,
            'latitude' => 23.7465000,
            'longitude' => 90.3760000,
            'reported_at' => now()->subDays(2),
        ]);
    }

    public function test_nearby_reports_are_suggested_as_possible_duplicates(): void
    {
        $original = $this->report();
        // ~40 m away, a day later, different wording.
        $nearby = $this->report(['title' => 'Rubbish at the lake', 'description' => 'Somebody left garbage here.', 'latitude' => 23.7468, 'longitude' => 90.3761, 'reported_at' => now()->subDay()]);
        // ~5 km away: never suggested.
        $far = $this->report(['latitude' => 23.79, 'longitude' => 90.40]);

        $this->withTokenFor($this->admin)->postJson("/api/v1/admin/waste-reports/{$nearby->id}/detect-duplicates")
            ->assertOk()->assertJsonPath('meta.found', 1)
            ->assertJsonPath('data.0.original.id', $original->id)
            ->assertJsonPath('data.0.duplicate.id', $nearby->id)
            ->assertJsonPath('data.0.review_status', 'pending')
            ->assertJsonPath('data.0.comparison.same_category', true);

        $pair = WasteReportDuplicate::sole();
        $this->assertContains($pair->detection_method->value, ['location', 'location_text']);
        $this->assertLessThan(60, $pair->distance_meters);
        $this->assertGreaterThan(0, $pair->similarity_score);
        $this->assertFalse(WasteReportDuplicate::involving($far->id)->exists());

        // Running it again refreshes the same pair instead of adding another.
        $this->postJson("/api/v1/admin/waste-reports/{$original->id}/detect-duplicates")->assertOk();
        $this->assertDatabaseCount('waste_report_duplicates', 1);
    }

    public function test_similar_descriptions_are_flagged_even_when_further_apart(): void
    {
        $original = $this->report();
        // ~700 m away (beyond the 150 m "nearby" threshold) with near-identical text.
        $similar = $this->report(['latitude' => 23.7528, 'longitude' => 90.3760, 'description' => 'Heaps of plastic bottles and bags dumped along the lake path by the bridge.']);
        // Same distance, unrelated text: not suggested.
        $this->report(['latitude' => 23.7400, 'longitude' => 90.3760, 'title' => 'Broken streetlight', 'description' => 'Electric pole leaning over the footpath.']);

        $found = app(DuplicateDetectionService::class)->detect($similar);

        $this->assertCount(1, $found);
        $this->assertSame('text', $found->first()->detection_method->value);
        $this->assertSame($original->id, $found->first()->original_report_id);
        $this->assertGreaterThan(0.45, $found->first()->signals['text_similarity']);
    }

    public function test_detection_runs_when_a_report_is_submitted_but_never_rejects_anything(): void
    {
        $original = $this->report();
        $resident = $this->userWithRole(RoleSlug::Resident);

        $this->withTokenFor($resident)->postJson('/api/v1/waste-reports', [
            'title' => 'Plastic bottles dumped by the lake',
            'description' => 'Heaps of plastic bottles and bags dumped along the lake path near the bridge.',
            'report_type' => 'general',
            'waste_category_id' => $this->plastic->id,
            'latitude' => 23.7466,
            'longitude' => 90.3760,
        ])->assertCreated();

        $new = WasteReport::latest('id')->first();
        $pair = WasteReportDuplicate::sole();
        $this->assertSame([$original->id, $new->id], [$pair->original_report_id, $pair->duplicate_report_id]);
        $this->assertSame(DuplicateReviewStatus::Pending, $pair->review_status);

        // Only a suggestion: both reports are untouched.
        $this->assertSame(ReportVerificationStatus::Pending, $new->fresh()->verification_status);
        $this->assertSame(WasteReportStatus::Submitted, $new->fresh()->status);
        $this->assertSame(ReportVerificationStatus::Pending, $original->fresh()->verification_status);
    }

    public function test_admin_can_confirm_a_duplicate_and_both_reports_are_kept(): void
    {
        $original = $this->report();
        $duplicate = $this->report(['latitude' => 23.7466, 'reported_at' => now()->subDay()]);
        $pair = app(DuplicateDetectionService::class)->detect($duplicate)->sole();
        $this->withTokenFor($this->admin);

        $this->getJson("/api/v1/admin/waste-report-duplicates/{$pair->id}")->assertOk()
            ->assertJsonStructure(['data' => ['original' => ['description', 'images', 'latitude', 'submitted_at', 'category'], 'duplicate', 'distance_meters', 'similarity_score']]);
        $this->patchJson("/api/v1/admin/waste-report-duplicates/{$pair->id}/review", ['decision' => 'pending'])->assertUnprocessable();

        $this->patchJson("/api/v1/admin/waste-report-duplicates/{$pair->id}/review", ['decision' => 'confirmed', 'review_notes' => 'Same pile, same photo angle'])
            ->assertOk()->assertJsonPath('data.review_status', 'confirmed')->assertJsonPath('data.reviewed_by.id', $this->admin->id);

        $duplicate->refresh();
        $this->assertSame(ReportVerificationStatus::Duplicate, $duplicate->verification_status);
        $this->assertSame($original->id, $duplicate->duplicate_of_id);
        $this->assertSame(WasteReportStatus::Rejected, $duplicate->status);
        $this->assertNull($duplicate->deleted_at);
        $this->assertSame(ReportVerificationStatus::Pending, $original->fresh()->verification_status);
        $this->assertDatabaseHas('waste_report_verification_histories', ['waste_report_id' => $duplicate->id, 'event' => 'duplicate', 'new_verification_status' => 'duplicate']);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => (new WasteReportDuplicate)->getMorphClass(), 'entity_id' => $pair->id, 'action' => 'updated']);
        Notification::assertSentTo($duplicate->user, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'duplicate_confirmed');

        // Final: it can't be changed afterwards.
        $this->patchJson("/api/v1/admin/waste-report-duplicates/{$pair->id}/review", ['decision' => 'separate'])->assertUnprocessable();

        // The reporter sees which report it duplicates, by reference only.
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($duplicate->user)->getJson("/api/v1/waste-reports/{$duplicate->id}")->assertOk()
            ->assertJsonPath('data.verification_status', 'duplicate')
            ->assertJsonPath('data.duplicate_of.reference_number', $original->reference_number)
            ->assertJsonMissingPath('data.duplicate_of.id');
    }

    public function test_admin_can_mark_separate_incidents_or_related_reports(): void
    {
        $a = $this->report();
        $b = $this->report(['latitude' => 23.7466]);
        $pair = app(DuplicateDetectionService::class)->detect($b)->sole();
        $this->withTokenFor($this->admin);

        $this->patchJson("/api/v1/admin/waste-report-duplicates/{$pair->id}/review", ['decision' => 'separate', 'review_notes' => 'Two different piles'])
            ->assertOk()->assertJsonPath('data.review_status', 'separate');
        $this->patchJson("/api/v1/admin/waste-report-duplicates/{$pair->id}/review", ['decision' => 'related'])
            ->assertOk()->assertJsonPath('data.review_status', 'related');

        $this->assertSame(ReportVerificationStatus::Pending, $a->fresh()->verification_status);
        $this->assertSame(ReportVerificationStatus::Pending, $b->fresh()->verification_status);

        // A reviewed pair is not reset by running detection again.
        app(DuplicateDetectionService::class)->detect($b);
        $this->assertSame(DuplicateReviewStatus::Related, $pair->fresh()->review_status);

        $this->getJson("/api/v1/admin/waste-reports/{$a->id}/duplicates")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_self_referencing_and_reversed_pairs_are_rejected_by_the_database(): void
    {
        $a = $this->report();
        $b = $this->report(['latitude' => 23.80]);

        try {
            WasteReportDuplicate::create(['original_report_id' => $a->id, 'duplicate_report_id' => $a->id, 'detection_method' => 'manual']);
            $this->fail('A report was linked to itself.');
        } catch (QueryException) {
            $this->assertDatabaseCount('waste_report_duplicates', 0);
        }

        WasteReportDuplicate::create(['original_report_id' => $a->id, 'duplicate_report_id' => $b->id, 'detection_method' => 'manual']);
        $this->expectException(QueryException::class);
        WasteReportDuplicate::create(['original_report_id' => $b->id, 'duplicate_report_id' => $a->id, 'detection_method' => 'manual']);
    }

    public function test_only_verifiers_can_see_or_review_duplicates(): void
    {
        $this->report();
        $b = $this->report(['latitude' => 23.7466]);
        $pair = app(DuplicateDetectionService::class)->detect($b)->sole();

        $this->withTokenFor($b->user);
        $this->getJson("/api/v1/admin/waste-reports/{$b->id}/duplicates")->assertForbidden();
        $this->patchJson("/api/v1/admin/waste-report-duplicates/{$pair->id}/review", ['decision' => 'confirmed'])->assertForbidden();
        $this->assertSame(DuplicateReviewStatus::Pending, $pair->fresh()->review_status);
    }
}
