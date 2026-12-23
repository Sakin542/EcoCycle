<?php

namespace App\Http\Resources;

use App\Models\WasteReportImage;
use App\Services\WasteReportImageService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WasteReportImage */
class WasteReportImageResource extends JsonResource
{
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
        ];
    }
}
