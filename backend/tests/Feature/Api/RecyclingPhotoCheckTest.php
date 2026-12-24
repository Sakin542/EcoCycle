<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Jobs\AnalyzeRecyclingPhoto;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterHour;
use App\Models\RecyclingCenterMaterial;
use App\Models\RecyclingItemPhoto;
use App\Models\RecyclingItemPhotoAnalysis;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Models\User;
use App\Services\Recycling\GradingAccuracyService;
use App\Services\Recycling\PhotoCheckService;
use App\Services\VisionClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/**
 * STEP 18, Part B: the photo check (existing models: material only) and the grade suggestion
 * (only from a trained grading model). The vision service is faked: no real AI runs here, and no
 * grade is ever invented.
 */
class RecyclingPhotoCheckTest extends TestCase
{
    use CollectionFixtures, RefreshDatabase;

    private User $manager;

    private RecyclingSubmission $submission;

    private RecyclingSubmissionItem $item;

    /** What the fake vision service answers next: an array, an HTTP status, or a Throwable. */
    private mixed $analyzeAnswer = null;

    private mixed $gradeAnswer = null;

    private function answer(mixed $a)
    {
        return match (true) {
            $a instanceof \Throwable => throw $a,
            is_int($a) => Http::response('error', $a),
            default => Http::response($a ?? []),
        };
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCollections(); // plastic category, Monday 4 Jan 2027
        Storage::fake('local');
        config(['services.vision.url' => 'http://vision.test', 'services.vision.token' => 't', 'services.vision.grading_enabled' => false, 'services.vision.grade_threshold' => 0.80]);
        $this->manager = $this->userWithRole(RoleSlug::RecyclingCenterManager);
        $center = RecyclingCenter::factory()->create(['manager_id' => $this->manager->id, 'processing_capacity' => 0]);
        RecyclingCenterHour::forceCreate(['recycling_center_id' => $center->id, 'weekday' => 2, 'opens_at' => '08:00', 'closes_at' => '18:00']);
        RecyclingCenterMaterial::forceCreate(['recycling_center_id' => $center->id, 'waste_category_id' => $this->category->id, 'item_key' => 0, 'active' => true, 'approval_status' => 'approved']);
        Http::fake(['vision.test/*' => fn (Request $r) => str_ends_with($r->url(), '/grade') ? $this->answer($this->gradeAnswer) : $this->answer($this->analyzeAnswer)]);
        $id = $this->withTokenFor($this->resident)->postJson('/api/v1/recycling/submissions', [
            'recycling_center_id' => $center->id, 'method' => 'drop_off', 'planned_date' => '2027-01-05', 'submit' => true,
            'items' => [['waste_category_id' => $this->category->id, 'estimated_quantity' => 4, 'estimated_unit' => 'kg']],
        ])->assertCreated()->json('data.id');
        $this->submission = RecyclingSubmission::findOrFail($id);
        $this->item = $this->submission->items()->firstOrFail();
        $this->as($this->manager)->postJson("/api/v1/recycling-center/submissions/{$id}/receive")->assertOk();
    }

    private function as(User $u): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($u);
    }

    /** Upload a center photo; with the sync queue the job runs at once (unless Queue::fake()). */
    private function centerPhoto(): RecyclingItemPhoto
    {
        $this->as($this->manager)->post("/api/v1/recycling-center/submissions/{$this->submission->id}/items/{$this->item->id}/photos",
            ['photo' => UploadedFile::fake()->image('p.jpg', 200, 150)], ['Accept' => 'application/json'])->assertCreated();

        return RecyclingItemPhoto::query()->latest('id')->firstOrFail();
    }

    private function analyse(RecyclingItemPhoto $photo): RecyclingItemPhotoAnalysis
    {
        (new AnalyzeRecyclingPhoto($photo->id))->handle(app(VisionClient::class), app(PhotoCheckService::class));

        return $photo->analysis()->firstOrFail();
    }

    private function analysis(array $classification, array $detections = []): array
    {
        return ['classification' => $classification, 'detections' => $detections, 'classifier_model' => 'efficientnet_b0', 'detector_model' => 'yolo'];
    }

    private function suggestion(): array
    {
        return $this->as($this->manager)->getJson("/api/v1/recycling-center/submissions/{$this->submission->id}")->assertOk()->json('data.items.0.suggestion');
    }

    // --- Photo check -------------------------------------------------------------------------

    public function test_every_check_result_with_careful_words(): void
    {
        Queue::fake();
        $photo = $this->centerPhoto();
        Queue::assertPushedOn('vision', AnalyzeRecyclingPhoto::class);

        $cases = [
            [['category' => 'plastic', 'confidence' => 0.95], [], 'ok', 'This may be plastic, as chosen.'],
            [['category' => 'glass', 'confidence' => 0.93], [], 'different_material', 'This may be glass. Please check.'],
            [['category' => 'plastic', 'confidence' => 0.91], [['item' => 'can', 'category' => 'metal', 'confidence' => 0.62, 'box' => [0, 0, 0.5, 0.5]]], 'mixed', 'This may be mixed with other materials (metal). Please check.'],
            [['category' => 'plastic', 'confidence' => 0.91], [['item' => 'can', 'category' => 'metal', 'confidence' => 0.40, 'box' => [0, 0, 0.5, 0.5]]], 'ok', null],
            [['category' => 'paper', 'confidence' => 0.55], [], 'unclear', 'Not sure what this photo shows. Please check it by eye.'],
        ];
        foreach ($cases as [$cls, $det, $result, $message]) {
            $this->analyzeAnswer = $this->analysis($cls, $det);
            $a = $this->analyse($photo);
            $this->assertSame($result, $a->check_result->value, json_encode($cls));
            if ($message) {
                $this->assertSame($message, $a->check_message);
            }
            $this->assertNull($a->suggested_grade); // the check never picks a grade
            $this->assertNull($this->item->fresh()->grade);
        }
    }

    public function test_bad_data_from_the_service_is_cleaned(): void
    {
        Queue::fake();
        $photo = $this->centerPhoto();
        $this->analyzeAnswer = ['classification' => ['category' => str_repeat('x', 300), 'confidence' => 7, 'top' => 'nope'],
            'detections' => [['item' => 'a'], 'junk', ['item' => 'can', 'category' => 'metal', 'confidence' => -3, 'box' => [2, 0, 0, 0]]]];
        $a = $this->analyse($photo);
        $this->assertSame(RecyclingItemPhotoAnalysis::COMPLETED, $a->status);
        $this->assertSame(40, strlen($a->predicted_category));
        $this->assertSame(1.0, $a->confidence);
        $this->assertCount(1, $a->detections);
        $this->assertEquals([1, 0, 0, 0], $a->detections[0]['box']);
    }

    public function test_vision_off_slow_or_failing_never_blocks_grading(): void
    {
        // Off: no job at all; the counter says the AI is not available.
        config(['services.vision.url' => null]);
        $off = $this->centerPhoto();
        $this->assertNull($off->analysis()->first()); // nothing was sent to the AI
        $this->assertSame('unavailable', $this->suggestion()['state']);
        $this->assertSame('AI check is not available.', $this->suggestion()['message']);

        // Slow (timeout) and failing (500): the analysis is marked failed, nothing else changes.
        config(['services.vision.url' => 'http://vision.test']);
        $this->analyzeAnswer = new ConnectionException('timed out');
        $slow = $this->centerPhoto();
        $this->assertSame(RecyclingItemPhotoAnalysis::FAILED, $slow->analysis()->first()->status);
        $this->analyzeAnswer = 500;
        $broken = $this->centerPhoto();
        $this->assertSame(RecyclingItemPhotoAnalysis::FAILED, $broken->analysis()->first()->status);

        $this->as($this->manager)->postJson("/api/v1/recycling-center/submissions/{$this->submission->id}/complete", ['items' => [
            ['id' => $this->item->id, 'waste_category_id' => $this->category->id, 'received_weight_kg' => 4, 'accepted_weight_kg' => 4, 'rejected_weight_kg' => 0, 'grade' => 'A'],
        ]])->assertOk()->assertJsonPath('data.status', 'completed');
    }

    // --- Grade suggestion --------------------------------------------------------------------

    private function graded(array $probs, ?string $grade = 'A', string $check = 'plastic'): RecyclingItemPhoto
    {
        $this->analyzeAnswer = $this->analysis(['category' => $check, 'confidence' => 0.95]);
        $this->gradeAnswer = ['grade' => $grade, 'confidence' => $grade ? max($probs) : null, 'probabilities' => $grade ? $probs : null, 'model' => 'grader-v1', 'reason' => $grade ? null : 'not trained'];

        return $this->centerPhoto();
    }

    public function test_grading_switched_off_or_no_grader_shows_no_ai_grade(): void
    {
        // Switched off (the default): /grade is not even called.
        $this->graded(['A' => 0.95, 'B' => 0.04, 'C' => 0.01]);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/grade'));
        $this->assertSame('none', $this->suggestion()['state']);
        $this->assertSame('No AI grade yet. Please grade by hand.', $this->suggestion()['message']);

        // On, but the service has no grader (or not for this material): still no grade.
        config(['services.vision.grading_enabled' => true]);
        $p = $this->graded([], null);
        $this->assertNull($p->analysis()->first()->suggested_grade);
        $this->assertSame('not trained', $p->analysis()->first()->grade_note);
        $this->assertSame('none', $this->suggestion()['state']);
    }

    public function test_low_confidence_and_a_failed_check_say_not_sure(): void
    {
        config(['services.vision.grading_enabled' => true]);
        $this->graded(['A' => 0.6, 'B' => 0.3, 'C' => 0.1]);
        $this->assertSame('not_sure', $this->suggestion()['state']);
        $this->assertSame('Not sure. Please grade by hand.', $this->suggestion()['message']);
        $this->assertNull($this->suggestion()['grade']);
    }

    public function test_a_different_material_photo_is_not_sure_even_with_a_confident_grade(): void
    {
        config(['services.vision.grading_enabled' => true]);
        $this->graded(['A' => 0.97, 'B' => 0.02, 'C' => 0.01], 'A', 'glass');
        $this->assertSame('not_sure', $this->suggestion()['state']);
    }

    public function test_several_center_photos_are_averaged_and_preferred_over_resident_photos(): void
    {
        config(['services.vision.grading_enabled' => true]);
        $this->graded(['A' => 0.90, 'B' => 0.08, 'C' => 0.02]);
        $this->graded(['A' => 0.74, 'B' => 0.20, 'C' => 0.06]);
        // A resident photo saying C is ignored while center photos exist.
        $resident = RecyclingItemPhoto::forceCreate(['recycling_submission_item_id' => $this->item->id, 'taken_by' => 'resident', 'path' => 'x.jpg', 'size_bytes' => 1]);
        RecyclingItemPhotoAnalysis::forceCreate(['recycling_item_photo_id' => $resident->id, 'status' => 'completed', 'check_result' => 'ok', 'suggested_grade' => 'C', 'grade_probabilities' => ['A' => 0, 'B' => 0, 'C' => 1], 'grader_model' => 'grader-v1']);

        $s = $this->suggestion();
        $this->assertSame('suggestion', $s['state']);
        $this->assertSame('A', $s['grade']);
        $this->assertEqualsWithDelta(0.82, $s['confidence'], 0.0001);
        $this->assertSame('AI suggests grade A (82%). Please check it.', $s['message']);
        $this->assertSame(2, $s['photos']);
    }

    public function test_a_suggestion_is_never_saved_as_the_grade_and_staff_choice_is_recorded(): void
    {
        config(['services.vision.grading_enabled' => true]);
        $this->graded(['A' => 0.92, 'B' => 0.06, 'C' => 0.02]);
        $this->assertNull($this->item->fresh()->grade);

        // Completing without a grade is refused: the AI never fills it in.
        $row = ['id' => $this->item->id, 'waste_category_id' => $this->category->id, 'received_weight_kg' => 4, 'accepted_weight_kg' => 4, 'rejected_weight_kg' => 0];
        $this->as($this->manager)->postJson("/api/v1/recycling-center/submissions/{$this->submission->id}/complete", ['items' => [$row]])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.grade');

        $this->as($this->manager)->postJson("/api/v1/recycling-center/submissions/{$this->submission->id}/complete", ['items' => [$row + ['grade' => 'B', 'suggestion_shown' => true, 'suggestion_before_choice' => false]]])->assertOk();
        $item = $this->item->fresh();
        $this->assertSame('B', $item->grade->value);
        $this->assertSame('A', $item->ai_suggested_grade);
        $this->assertFalse($item->ai_agreed);
        $this->assertTrue($item->ai_suggestion_shown);
        $this->assertFalse($item->ai_shown_before_choice);

        $admin = $this->userWithRole(RoleSlug::Admin);
        $report = $this->as($admin)->getJson('/api/v1/admin/recycling/accuracy')->assertOk();
        $this->assertSame(1, $report->json('data.suggestions'));
        $this->assertSame(0.0, (float) $report->json('data.agreement_percent'));
        $this->assertSame(1, $report->json('data.confusion.A.B'));
        $this->assertSame(1, $report->json('data.photos.collected.0.photos.B'));
        $this->assertSame(199, $report->json('data.photos.collected.0.still_needed.B'));

        // Step 18 follow-up: lots and places per grade, and the owner's imported photos (a counts-only summary).
        $this->assertSame(['photos' => 1, 'lots' => 1, 'places' => 1], $report->json('data.photos.collected.0.grades.B.center'));
        $this->assertSame(['photos' => 200, 'lots' => 50, 'places' => 3], $report->json('data.photos.target'));
        Storage::fake('local');
        Storage::disk('local')->put(GradingAccuracyService::OWN_SUMMARY, json_encode(['updated_at' => '2026-12-25T10:00:00+06:00', 'materials' => [
            $this->category->slug => ['B' => ['photos' => 10, 'lots' => 4, 'places' => 2], 'A' => ['photos' => -5]],
            'Not a slug!' => ['A' => ['photos' => 99]],
        ]]));
        $report = $this->as($admin)->getJson('/api/v1/admin/recycling/accuracy')->assertOk();
        $this->assertCount(1, $report->json('data.photos.collected'), 'a malformed material in the summary is ignored');
        $b = $report->json('data.photos.collected.0.grades.B');
        $this->assertSame(['photos' => 10, 'lots' => 4, 'places' => 2], $b['own']);
        $this->assertSame(['photos' => 11, 'lots' => 5, 'places' => 3], $b['total']);
        $this->assertSame(['photos' => 189, 'lots' => 45], $b['missing']);
        $this->assertSame(0, $report->json('data.photos.collected.0.grades.A.own.photos'), 'negative counts become 0');
        $this->assertSame(11, $report->json('data.photos.collected.0.photos.B'));
        $this->assertFalse($report->json('data.photos.collected.0.ready_for_training'));
        $this->assertSame('2026-12-25T10:00:00+06:00', $report->json('data.photos.own_summary_updated_at'));
    }

    public function test_residents_never_receive_ai_data(): void
    {
        config(['services.vision.grading_enabled' => true]);
        $this->graded(['A' => 0.92, 'B' => 0.06, 'C' => 0.02], 'A', 'glass'); // check: different material
        $json = $this->as($this->resident)->getJson("/api/v1/recycling/submissions/{$this->submission->id}")->assertOk();
        $raw = $json->getContent();
        foreach (['suggestion', 'grade_probabilities', 'predicted_category', 'confidence', 'grader', 'check_message', 'efficientnet'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw, "resident payload leaks {$secret}");
        }
        $this->assertSame('This may be a different material than the one chosen. Please check before you go.', $json->json('data.items.0.photos.0.tip'));
        $this->as($this->resident)->getJson('/api/v1/admin/recycling/accuracy')->assertForbidden();
    }
}
