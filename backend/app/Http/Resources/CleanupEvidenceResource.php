<?php

namespace App\Http\Resources;

use App\Models\CleanupEvidence;
use App\Services\CleanupEvidenceService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A before/after cleanup photo. The URL is signed and expires (CleanupEvidenceService::URL_TTL_MINUTES). @mixin CleanupEvidence */
class CleanupEvidenceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cleanup_assignment_id' => $this->cleanup_assignment_id,
            'image_type' => $this->image_type?->value,
            'image_type_label' => $this->image_type?->label(),
            'url' => app(CleanupEvidenceService::class)->url($this->resource),
            'description' => $this->description,
            'original_filename' => $this->original_filename,
            'mime_type' => $this->mime_type,
            'file_size' => $this->file_size,
            'file_hash' => $this->file_hash,
            'width' => $this->width,
            'height' => $this->height,
            'latitude' => $this->latitude === null ? null : (float) $this->latitude,
            'longitude' => $this->longitude === null ? null : (float) $this->longitude,
            'captured_at' => $this->captured_at?->toIso8601String(),
            'uploaded_at' => $this->uploaded_at?->toIso8601String(),
            'uploaded_by' => $this->whenLoaded('uploader', fn () => $this->uploader ? ['id' => $this->uploader->id, 'name' => $this->uploader->name] : null),
            'can_delete' => $request->user()?->id === $this->uploaded_by,
        ];
    }
}
