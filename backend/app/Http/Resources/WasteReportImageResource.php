<?php

namespace App\Http\Resources;

use App\Models\WasteReportImage;
use App\Services\WasteReportImageService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WasteReportImage */
class WasteReportImageResource extends JsonResource
{
    private bool $withAnalysis = false;

    /** Staff only: include what the vision models found in this photo. */
    public function withAnalysis(bool $on = true): static
    {
        $this->withAnalysis = $on;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // Signed and short-lived (WasteReportImageService::URL_TTL_MINUTES); fetch the report again for fresh links.
            'url' => app(WasteReportImageService::class)->url($this->resource),
            'original_filename' => $this->original_filename,
            'mime_type' => $this->mime_type,
            'file_size' => $this->file_size,
            'width' => $this->width,
            'height' => $this->height,
            'uploaded_at' => $this->uploaded_at?->toIso8601String(),
            $this->mergeWhen($this->withAnalysis, fn () => ['analysis' => $this->analysis ? [
                'status' => $this->analysis->status,
                'predicted_category' => $this->analysis->predicted_category,
                'confidence' => $this->analysis->confidence,
                'top_predictions' => $this->analysis->top_predictions ?? [],
                'detections' => $this->analysis->detections ?? [],
                'error' => $this->analysis->status === 'failed' ? $this->analysis->error : null,
                'analysed_at' => $this->analysis->analysed_at?->toIso8601String(),
                'corrected_category' => $this->analysis->corrected_category,
                'corrected_at' => $this->analysis->corrected_at?->toIso8601String(),
            ] : null]),
        ];
    }
}
