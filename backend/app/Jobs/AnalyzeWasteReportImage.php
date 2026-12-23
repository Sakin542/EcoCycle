<?php

namespace App\Jobs;

use App\Models\WasteReportImage;
use App\Models\WasteReportImageAnalysis;
use App\Services\VisionClient;
use App\Services\WasteReportImageService;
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
        $classification = $result['classification'] ?? null;

        $analysis->forceFill([
            'status' => WasteReportImageAnalysis::COMPLETED,
            'predicted_category' => $classification['category'] ?? null,
            'confidence' => $classification['confidence'] ?? null,
            'top_predictions' => $classification['top'] ?? null,
            'detections' => $this->cleanDetections($result['detections'] ?? []),
            'classifier_model' => isset($result['classifier_model']) ? Str::limit((string) $result['classifier_model'], 60, '') : null,
            'detector_model' => isset($result['detector_model']) ? Str::limit((string) $result['detector_model'], 60, '') : null,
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

    /**
     * The service's answer is still external input: keep only the expected fields.
     *
     * @param  array<int, mixed>  $detections
     * @return list<array{item: string, category: string, confidence: float, box: list<float>}>
     */
    private function cleanDetections(array $detections): array
    {
        $clean = [];
        foreach (array_slice($detections, 0, 50) as $d) {
            if (! is_array($d) || ! isset($d['item'], $d['category'], $d['confidence'], $d['box']) || count((array) $d['box']) !== 4) {
                continue;
            }
            $clean[] = [
                'item' => Str::limit((string) $d['item'], 40, ''),
                'category' => Str::limit((string) $d['category'], 40, ''),
                'confidence' => round(min(1, max(0, (float) $d['confidence'])), 4),
                'box' => array_map(fn ($v) => round(min(1, max(0, (float) $v)), 4), array_values((array) $d['box'])),
            ];
        }

        return $clean;
    }
}
