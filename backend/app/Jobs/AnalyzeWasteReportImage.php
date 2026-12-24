<?php

namespace App\Jobs;

use App\Models\WasteReportImage;
use App\Models\WasteReportImageAnalysis;
use App\Services\VisionClient;
use App\Services\WasteReportImageService;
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
 * Sends one report photo to the vision service and stores what it found
 * (suggested category + detected items). Runs on the "vision" queue so a slow
 * or offline service never delays the upload itself.
 */
class AnalyzeWasteReportImage implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public int $timeout = 120;

    public function __construct(public readonly int $imageId)
    {
        $this->onQueue(config('services.vision.queue', 'vision'));
    }

    public function uniqueId(): string
    {
        return (string) $this->imageId;
    }

    public function handle(VisionClient $vision): void
    {
        $image = WasteReportImage::find($this->imageId);
        if (! $image) {
            return; // photo removed before it was analysed
        }

        $analysis = WasteReportImageAnalysis::firstOrNew(['waste_report_image_id' => $image->id]);
        $analysis->forceFill(['status' => WasteReportImageAnalysis::PENDING, 'attempts' => $analysis->attempts + 1, 'error' => null])->save();

        $disk = Storage::disk(WasteReportImageService::DISK);
        if (! $disk->exists($image->file_path)) {
            $analysis->forceFill(['status' => WasteReportImageAnalysis::FAILED, 'error' => 'Photo file is missing.'])->save();

            return;
        }

        try {
            $result = $vision->analyze($disk->get($image->file_path), basename($image->file_path));
        } catch (Throwable $e) {
            // On a real queue, let it retry; inline (sync) or on the last try, record the failure
            // instead of breaking the upload that triggered it.
            if ($this->job && ! $this->job instanceof SyncJob && $this->attempts() < $this->tries) {
                throw $e;
            }
            $this->failed($e);

            return;
        }
        $classification = VisionResult::classification($result['classification'] ?? null);

        $analysis->forceFill([
            'status' => WasteReportImageAnalysis::COMPLETED,
            'predicted_category' => $classification['category'],
            'confidence' => $classification['confidence'],
            'top_predictions' => $classification['top'],
            'detections' => VisionResult::detections($result['detections'] ?? []),
            'classifier_model' => VisionResult::model($result['classifier_model'] ?? null),
            'detector_model' => VisionResult::model($result['detector_model'] ?? null),
            'error' => null,
            'analysed_at' => now(),
        ])->save();
    }

    public function failed(Throwable $e): void
    {
        WasteReportImageAnalysis::updateOrCreate(
            ['waste_report_image_id' => $this->imageId],
            ['status' => WasteReportImageAnalysis::FAILED, 'error' => Str::limit($e->getMessage(), 250)],
        );
    }
}
