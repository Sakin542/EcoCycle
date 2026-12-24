<?php

namespace App\Jobs;

use App\Models\RecyclingItemPhoto;
use App\Models\RecyclingItemPhotoAnalysis;
use App\Services\Recycling\PhotoCheckService;
use App\Services\Recycling\RecyclingSubmissionService;
use App\Services\VisionClient;
use App\Support\VisionResult;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks one recycling photo (STEP 18, Part B) on the "vision" queue, like
 * AnalyzeWasteReportImage: the material check with the existing models and, only when grading is
 * switched on, the grading model's answer. A slow, failing or switched-off vision service never
 * affects the submission or grading: staff simply grade by hand.
 */
class AnalyzeRecyclingPhoto implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public int $timeout = 120;

    public function __construct(public readonly int $photoId)
    {
        $this->onQueue(config('services.vision.queue', 'vision'));
    }

    public function uniqueId(): string
    {
        return 'recycling-'.$this->photoId;
    }

    public function handle(VisionClient $vision, PhotoCheckService $checks): void
    {
        $photo = RecyclingItemPhoto::query()->with('item.category')->find($this->photoId);
        if (! $photo || ! $photo->item) {
            return; // removed before it was analysed
        }
        $analysis = RecyclingItemPhotoAnalysis::query()->where('recycling_item_photo_id', $photo->id)->first() ?? new RecyclingItemPhotoAnalysis;
        $analysis->forceFill(['recycling_item_photo_id' => $photo->id, 'status' => RecyclingItemPhotoAnalysis::PENDING, 'attempts' => $analysis->attempts + 1, 'error' => null])->save();

        $disk = Storage::disk(RecyclingSubmissionService::DISK);
        if (! $disk->exists($photo->path)) {
            $analysis->forceFill(['status' => RecyclingItemPhotoAnalysis::FAILED, 'error' => 'Photo file is missing.'])->save();

            return;
        }
        $bytes = $disk->get($photo->path);
        $material = (string) $photo->item->category?->slug;

        try {
            $result = $vision->analyze($bytes, basename($photo->path));
        } catch (Throwable $e) {
            if ($this->job && ! $this->job instanceof SyncJob && $this->attempts() < $this->tries) {
                throw $e;
            }
            $this->failed($e);

            return;
        }
        $classification = VisionResult::classification($result['classification'] ?? null);
        $detections = VisionResult::detections($result['detections'] ?? []);
        $check = $checks->check($material, $classification, $detections);

        // Grade: only from a trained model, only when switched on. Failure here leaves the check.
        $grade = ['grade' => null, 'confidence' => null, 'probabilities' => null, 'model' => null, 'reason' => 'Grading is switched off.'];
        if (config('services.vision.grading_enabled')) {
            try {
                $grade = VisionResult::grade($vision->grade($bytes, basename($photo->path), $material));
            } catch (Throwable $e) {
                $grade['reason'] = 'The grading model did not answer.';
            }
        }

        $analysis->forceFill([
            'status' => RecyclingItemPhotoAnalysis::COMPLETED,
            'predicted_category' => $classification['category'],
            'confidence' => $classification['confidence'],
            'top_predictions' => $classification['top'],
            'detections' => $detections,
            'classifier_model' => VisionResult::model($result['classifier_model'] ?? null),
            'check_result' => $check['result'],
            'check_message' => Str::limit($check['message'], 250, ''),
            'suggested_grade' => $grade['grade'],
            'grade_confidence' => $grade['confidence'],
            'grade_probabilities' => $grade['probabilities'],
            'grader_model' => $grade['model'],
            'grade_note' => $grade['reason'] ? Str::limit($grade['reason'], 250, '') : null,
            'error' => null,
            'analysed_at' => now(),
        ])->save();
    }

    public function failed(Throwable $e): void
    {
        if (! RecyclingItemPhoto::query()->whereKey($this->photoId)->exists()) {
            return;
        }
        $analysis = RecyclingItemPhotoAnalysis::query()->where('recycling_item_photo_id', $this->photoId)->first() ?? new RecyclingItemPhotoAnalysis;
        $analysis->forceFill(['recycling_item_photo_id' => $this->photoId, 'status' => RecyclingItemPhotoAnalysis::FAILED, 'error' => Str::limit($e->getMessage(), 250)])->save();
    }
}
