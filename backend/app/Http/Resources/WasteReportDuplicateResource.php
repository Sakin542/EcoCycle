<?php

namespace App\Http\Resources;

use App\Models\WasteReport;
use App\Models\WasteReportDuplicate;
use App\Services\WasteReportImageService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A suggested or reviewed duplicate pair, with enough of both reports to compare them
 * side by side: location, dates, category, type, description and photos (STEP 09).
 *
 * @mixin WasteReportDuplicate
 */
class WasteReportDuplicateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'similarity_score' => $this->similarity_score,
            'distance_meters' => $this->distance_meters,
            'signals' => $this->signals ?? [],
            'detection_method' => $this->detection_method?->value,
            'detection_method_label' => $this->detection_method?->label(),
            'review_status' => $this->review_status?->value,
            'review_status_label' => $this->review_status?->label(),
            'review_notes' => $this->review_notes,
            'reviewed_by' => $this->whenLoaded('reviewer', fn () => $this->reviewer ? ['id' => $this->reviewer->id, 'name' => $this->reviewer->name] : null),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'original' => $this->whenLoaded('original', fn () => $this->summary($this->original)),
            'duplicate' => $this->whenLoaded('duplicate', fn () => $this->summary($this->duplicate)),
            'comparison' => $this->whenLoaded('original', fn () => $this->relationLoaded('duplicate') && $this->original && $this->duplicate ? [
                'same_category' => $this->original->waste_category_id !== null && $this->original->waste_category_id === $this->duplicate->waste_category_id,
                'same_report_type' => $this->original->report_type === $this->duplicate->report_type,
                'hours_apart' => (int) abs($this->original->reported_at?->diffInHours($this->duplicate->reported_at) ?? 0),
            ] : null),
            'can_review' => $this->review_status?->value !== 'confirmed',
        ];
    }

    /** @return array<string, mixed>|null */
    private function summary(?WasteReport $report): ?array
    {
        if (! $report) {
            return null;
        }
        $images = app(WasteReportImageService::class);

        return [
            'id' => $report->id,
            'reference_number' => $report->reference_number,
            'title' => $report->title,
            'description' => $report->description,
            'report_type' => $report->report_type?->value,
            'report_type_label' => $report->report_type?->label(),
            'priority' => $report->priority?->value,
            'status' => $report->status?->value,
            'status_label' => $report->status?->label(),
            'verification_status' => $report->verification_status?->value,
            'verification_status_label' => $report->verification_status?->label(),
            'category' => $report->relationLoaded('category') && $report->category ? ['id' => $report->category->id, 'name' => $report->category->name] : null,
            'latitude' => $report->latitude === null ? null : (float) $report->latitude,
            'longitude' => $report->longitude === null ? null : (float) $report->longitude,
            'location_description' => $report->location_description,
            'reporter' => $report->relationLoaded('user') && $report->user ? ['id' => $report->user->id, 'name' => $report->user->name] : null,
            'submitted_at' => $report->reported_at?->toIso8601String(),
            'withdrawn' => $report->trashed(),
            'images' => $report->relationLoaded('images') ? $report->images->map(fn ($img) => ['id' => $img->id, 'url' => $images->url($img)])->values() : [],
        ];
    }
}
