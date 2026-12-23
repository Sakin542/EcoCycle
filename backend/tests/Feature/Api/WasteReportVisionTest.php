<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Enums\WasteReportStatus;
use App\Jobs\AnalyzeWasteReportImage;
use App\Models\WasteCategory;
use App\Models\WasteReport;
use App\Models\WasteReportImageAnalysis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** STEP 08b: AI photo analysis through the vision service. */
class WasteReportVisionTest extends TestCase
{
    use RefreshDatabase;

    private WasteCategory $plastic;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        Notification::fake();
        config(['services.vision.url' => 'http://vision.test', 'services.vision.token' => 'secret-token']);
        $this->plastic = WasteCategory::factory()->create(['slug' => 'plastic', 'name' => 'Plastic']);
    }

    private function fakeVision(array $body = [], int $status = 200): void
    {
        Http::fake(['vision.test/*' => Http::response($body ?: [
            'classification' => ['category' => 'plastic', 'confidence' => 0.91, 'top' => [['category' => 'plastic', 'confidence' => 0.91], ['category' => 'general-waste', 'confidence' => 0.05]]],
            'detections' => [
                ['item' => 'plastic_bottle', 'category' => 'plastic', 'confidence' => 0.88, 'box' => [0.1, 0.2, 0.3, 0.6]],
                ['item' => 'battery', 'category' => 'hazardous', 'confidence' => 0.64, 'box' => [0.5, 0.5, 0.6, 0.7]],
            ],
            'classifier_model' => 'efficientnet_b0',
            'detector_model' => 'yolo',
        ], $status)]);
    }

    private function createReport(): WasteReport
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident))->post('/api/v1/waste-reports', [
            'title' => 'Plastic bottles by the road', 'description' => 'Lots of bottles thrown along the roadside.',
            'report_type' => 'roadside', 'waste_category_id' => $this->plastic->id, 'latitude' => 23.8, 'longitude' => 90.4,
            'images' => [UploadedFile::fake()->image('a.jpg', 400, 300)],
        ], ['Accept' => 'application/json'])->assertCreated();

        return WasteReport::firstOrFail();
    }

    public function test_uploading_a_photo_queues_analysis_on_the_vision_queue(): void
    {
        Queue::fake();
        $this->createReport();

        Queue::assertPushedOn('vision', AnalyzeWasteReportImage::class);
    }

    public function test_no_analysis_is_queued_when_the_service_is_not_configured(): void
    {
        config(['services.vision.url' => null]);
        Queue::fake();
        $this->createReport();

        Queue::assertNotPushed(AnalyzeWasteReportImage::class);
    }

    public function test_the_job_stores_the_result_and_staff_see_a_suggestion(): void
    {
        $this->fakeVision();
        $report = $this->createReport(); // the sync queue runs the job straight away

        Http::assertSent(fn (Request $r) => $r->url() === 'http://vision.test/analyze' && $r->header('X-Vision-Token')[0] === 'secret-token');
        $analysis = WasteReportImageAnalysis::firstOrFail();
        $this->assertSame('completed', $analysis->status);
        $this->assertSame('plastic', $analysis->predicted_category);
        $this->assertSame(0.91, $analysis->confidence);
        $this->assertCount(2, $analysis->detections);

        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin))->getJson("/api/v1/admin/waste-reports/{$report->id}")
            ->assertOk()
            ->assertJsonPath('data.ai_suggestion.category', 'plastic')
            ->assertJsonPath('data.ai_suggestion.matches_reporter', true)
            ->assertJsonPath('data.ai_suggestion.possibly_hazardous', true)
            ->assertJsonPath('data.ai_suggestion.items.0.item', 'plastic_bottle')
            ->assertJsonPath('data.images.0.analysis.detections.1.item', 'battery');
    }

    public function test_the_reporter_does_not_see_ai_results(): void
    {
        $this->fakeVision();
        $report = $this->createReport();

        $body = $this->getJson("/api/v1/waste-reports/{$report->id}")->assertOk()->assertJsonMissingPath('data.ai_suggestion')->getContent();
        $this->assertStringNotContainsString('plastic_bottle', $body);
        $this->assertStringNotContainsString('analysis', $body);
    }

    public function test_bad_service_output_is_sanitised(): void
    {
        $this->fakeVision([
            'classification' => ['category' => 'plastic', 'confidence' => 0.5, 'top' => []],
            'detections' => [
                ['item' => 'can', 'category' => 'metal', 'confidence' => 7, 'box' => [-1, 0.2, 2, 0.5]],
                ['item' => 'broken'],
                'garbage',
            ],
        ]);
        $this->createReport();

        $detections = WasteReportImageAnalysis::firstOrFail()->detections;
        $this->assertCount(1, $detections);
        $this->assertSame(1.0, (float) $detections[0]['confidence']);
        $this->assertSame([0, 0.2, 1, 0.5], array_map(fn ($v) => $v + 0, $detections[0]['box']));
    }

    public function test_a_failing_service_marks_the_analysis_failed_without_breaking_the_upload(): void
    {
        $this->fakeVision(['detail' => 'down'], 503);
        $report = $this->createReport();

        $this->assertSame('failed', WasteReportImageAnalysis::firstOrFail()->status);
        $this->assertSame(WasteReportStatus::Submitted, $report->fresh()->status);
    }

    public function test_the_export_command_writes_only_confirmed_photos_by_category(): void
    {
        $this->fakeVision();
        $report = $this->createReport();
        $this->artisan('vision:export-training-data')->assertSuccessful();
        $this->assertSame([], Storage::disk('local')->allFiles('training-export'));

        $report->forceFill(['status' => WasteReportStatus::Verified])->save();
        $this->artisan('vision:export-training-data')->assertSuccessful();
        $files = Storage::disk('local')->allFiles('training-export');
        $this->assertCount(1, $files);
        $this->assertStringStartsWith('training-export/plastic/r'.$report->id.'_', $files[0]);
    }

    public function test_the_analyze_command_queues_photos_without_results(): void
    {
        config(['services.vision.url' => null]);
        $this->createReport();
        config(['services.vision.url' => 'http://vision.test']);
        Queue::fake();

        $this->artisan('vision:analyze')->expectsOutputToContain('Queued 1')->assertSuccessful();
        Queue::assertPushed(AnalyzeWasteReportImage::class, 1);
    }
}
