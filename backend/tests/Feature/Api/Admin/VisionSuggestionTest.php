<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\RoleSlug;
use App\Enums\WasteReportStatus;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteReport;
use App\Models\WasteReportImageAnalysis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The detailed AI suggestion, the "not sure" threshold and staff corrections. */
class VisionSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private WasteCategory $plastic;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->plastic = WasteCategory::factory()->create([
            'slug' => 'plastic', 'name' => 'Plastic', 'recyclable' => 'yes', 'biodegradable' => 'no',
            'recycling_info' => 'Rinse bottles and remove caps.', 'disposal_guidance' => 'Keep plastic dry and separate.',
            'safety_notice' => null,
        ]);
        WasteCategory::factory()->create(['slug' => 'e-waste', 'name' => 'E-Waste', 'safety_notice' => 'Batteries can leak or catch fire.']);
        WasteCategory::factory()->create(['slug' => 'general-waste', 'name' => 'General Waste']);
    }

    /** A report with one analysed photo per entry: [category, confidence, top predictions, detections]. */
    private function report(array $photos, array $attributes = []): WasteReport
    {
        $report = WasteReport::factory()->for($this->userWithRole(RoleSlug::Resident))->create($attributes + ['waste_category_id' => $this->plastic->id]);
        foreach ($photos as $i => [$category, $confidence, $top, $detections]) {
            $path = "waste-reports/{$report->id}/p{$i}.jpg";
            Storage::disk('local')->put($path, 'img');
            $image = $report->images()->create(['file_path' => $path, 'mime_type' => 'image/jpeg', 'file_size' => 3, 'uploaded_at' => now()]);
            WasteReportImageAnalysis::create([
                'waste_report_image_id' => $image->id, 'status' => 'completed', 'predicted_category' => $category,
                'confidence' => $confidence, 'top_predictions' => $top, 'detections' => $detections,
                'classifier_model' => 'efficientnet_b0', 'detector_model' => 'yolo11s', 'analysed_at' => now(),
            ]);
        }

        return $report;
    }

    private function suggestion(WasteReport $report): array
    {
        return $this->withTokenFor($this->admin)->getJson("/api/v1/admin/waste-reports/{$report->id}")->assertOk()->json('data.ai_suggestion');
    }

    public function test_a_confident_answer_comes_with_full_detail_and_catalogue_guidance(): void
    {
        $bottle = ['item' => 'plastic_bottle', 'category' => 'plastic', 'confidence' => 0.9, 'box' => [0.1, 0.1, 0.4, 0.5]];
        $report = $this->report([
            ['plastic', 0.95, [['category' => 'plastic', 'confidence' => 0.95], ['category' => 'general-waste', 'confidence' => 0.03]], [$bottle, $bottle]],
            ['plastic', 0.89, [['category' => 'plastic', 'confidence' => 0.89], ['category' => 'e-waste', 'confidence' => 0.06]],
                [$bottle, ['item' => 'battery', 'category' => 'hazardous', 'confidence' => 0.7, 'box' => [0.5, 0.5, 0.6, 0.6]]]],
        ]);

        $s = $this->suggestion($report);
        $this->assertSame('confident', $s['verdict']);
        $this->assertTrue($s['confident']);
        $this->assertSame('plastic', $s['category']);
        $this->assertSame(0.92, $s['confidence']);              // averaged over the 2 photos
        $this->assertSame(['agree' => 2, 'total' => 2], $s['photo_agreement']);
        $this->assertSame(['plastic', 'e-waste', 'general-waste'], array_column($s['top_predictions'], 'category')); // averaged: 0.92, 0.03, 0.015
        $this->assertSame(4, $s['item_total']);
        $this->assertSame('Plastic bottle', $s['items'][0]['name']);
        $this->assertSame(3, $s['items'][0]['count']);
        $this->assertSame(['plastic', 'hazardous'], array_column($s['materials'], 'category'));
        $this->assertTrue($s['possibly_hazardous']);
        $this->assertSame(['Battery'], $s['hazard_items']);
        $this->assertSame('Rinse bottles and remove caps.', $s['guidance']['recycling_info']);
        $this->assertSame('yes', $s['guidance']['recyclable']);
        $this->assertTrue($s['matches_reporter']);
        $this->assertSame('efficientnet_b0', $s['models']['classifier']);
    }

    public function test_below_the_threshold_the_ai_is_not_sure_and_gives_no_guidance(): void
    {
        $report = $this->report([['plastic', 0.62, [['category' => 'plastic', 'confidence' => 0.62], ['category' => 'general-waste', 'confidence' => 0.3]], []]]);

        $s = $this->suggestion($report);
        $this->assertSame('uncertain', $s['verdict']);
        $this->assertFalse($s['confident']);
        $this->assertSame(0.85, $s['threshold']);
        $this->assertSame('plastic', $s['category']); // still offered as a best guess
        $this->assertNull($s['guidance']);

        config(['services.vision.confident_threshold' => 0.6]);
        $this->forgetAuthenticatedUser();
        $this->assertSame('confident', $this->suggestion($report)['verdict']);
    }

    public function test_staff_can_correct_the_ai_and_the_correction_wins(): void
    {
        $report = $this->report([['plastic', 0.55, [['category' => 'plastic', 'confidence' => 0.55]], []]]);
        $this->withTokenFor($this->admin);
        $url = "/api/v1/admin/waste-reports/{$report->id}/ai-correction";

        $this->patchJson($url, ['category' => 'not-a-category'])->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->patchJson($url, ['category' => 'e-waste', 'note' => 'Old router and cables'])->assertOk()
            ->assertJsonPath('data.ai_suggestion.verdict', 'corrected')
            ->assertJsonPath('data.ai_suggestion.correction.category', 'e-waste')
            ->assertJsonPath('data.ai_suggestion.correction.by', $this->admin->name)
            ->assertJsonPath('data.ai_suggestion.guidance.safety_notice', 'Batteries can leak or catch fire.')
            ->assertJsonPath('data.images.0.analysis.corrected_category', 'e-waste')
            ->assertJsonPath('data.images.0.analysis.predicted_category', 'plastic'); // the model's answer is kept

        $analysis = WasteReportImageAnalysis::sole();
        $this->assertSame($this->admin->id, $analysis->corrected_by);
        $this->assertTrue(AuditLog::where('action', 'ai_corrected')->where('entity_id', $analysis->id)->exists());

        // Clearing returns to the model's own answer.
        $this->patchJson($url, ['category' => null])->assertOk()->assertJsonPath('data.ai_suggestion.verdict', 'uncertain');
        $this->assertNull($analysis->fresh()->corrected_category);
        $this->assertTrue(AuditLog::where('action', 'ai_correction_cleared')->exists());
    }

    public function test_only_staff_can_correct_and_only_finished_analyses(): void
    {
        $report = $this->report([['plastic', 0.55, [], []]]);
        $this->withTokenFor($report->user)->patchJson("/api/v1/admin/waste-reports/{$report->id}/ai-correction", ['category' => 'e-waste'])->assertForbidden();
        $this->assertNull(WasteReportImageAnalysis::sole()->corrected_category);

        $empty = WasteReport::factory()->create();
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->admin)->patchJson("/api/v1/admin/waste-reports/{$empty->id}/ai-correction", ['category' => 'e-waste'])->assertUnprocessable();
    }

    public function test_corrected_photos_are_exported_for_training_under_the_corrected_label(): void
    {
        $corrected = $this->report([['plastic', 0.5, [], []]]); // still submitted, but staff corrected the AI
        $confirmed = $this->report([['plastic', 0.97, [], []]], ['status' => WasteReportStatus::Verified]);
        $this->report([['plastic', 0.97, [], []]]); // neither confirmed nor corrected: skipped
        $this->withTokenFor($this->admin)->patchJson("/api/v1/admin/waste-reports/{$corrected->id}/ai-correction", ['category' => 'e-waste'])->assertOk();

        $this->artisan('vision:export-training-data', ['--dir' => 'export-test'])->assertSuccessful()
            ->expectsOutputToContain('(1 staff-corrected, 1 from confirmed reports)');
        $files = Storage::disk('local')->allFiles('export-test');
        $this->assertCount(2, $files);
        $this->assertTrue(collect($files)->contains(fn ($f) => str_starts_with($f, 'export-test/e-waste/r'.$corrected->id.'_')));
        $this->assertTrue(collect($files)->contains(fn ($f) => str_starts_with($f, 'export-test/plastic/r'.$confirmed->id.'_')));

        $this->artisan('vision:export-training-data', ['--dir' => 'only-fixes', '--corrections-only' => true])->assertSuccessful();
        $this->assertCount(1, Storage::disk('local')->allFiles('only-fixes'));
    }
}
