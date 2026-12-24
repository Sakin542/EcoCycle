<?php

namespace App\Http\Resources;

use App\Models\SmartBinProblemReport;
use App\Services\SmartBins\BinReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A bin problem report with its resident reporters (STEP 15), for staff and collectors.
 * Collectors never see residents' names (forCollector). "Reported full, not confirmed" until
 * someone checks it. A far-away reporter is a warning, not a reason to reject.
 *
 * @mixin SmartBinProblemReport
 */
class BinReportResource extends JsonResource
{
    private bool $staff = true;

    private ?int $distance = null;

    public function forCollector(?int $distance = null): static
    {
        $this->staff = false;
        $this->distance = $distance;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $files = app(BinReportService::class);
        $far = (int) config('ecocycle.bin_monitoring.resident_far_warning_meters');

        return [
            'id' => $this->id,
            'type' => $this->type?->value,
            'type_label' => $this->type?->label(),
            'source' => $this->source?->value ?? 'staff',
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'review_result' => $this->review_result?->value,
            'review_label' => $this->resource->reviewLabel(),
            'awaiting_review' => $this->resource->awaitingReview(),
            'description' => $this->description,
            'photo_url' => $files->photoUrl($this->photo_path),
            'reporter_count' => $this->reporter_count,
            'far_reporter_count' => $this->far_reporter_count,
            'far_warning' => $this->far_reporter_count > 0 ? ($this->far_reporter_count === 1 ? '1 person' : "{$this->far_reporter_count} people")." reported from more than {$far} m away." : null,
            'confirmed_level' => $this->confirmed_level,
            'review_note' => $this->review_note,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'resolution_note' => $this->resolution_note,
            'distance_m' => $this->distance,
            'bin' => $this->whenLoaded('smartBin', fn () => $this->smartBin ? [
                'id' => $this->smartBin->id,
                'bin_code' => $this->smartBin->bin_code,
                'name' => $this->smartBin->name,
                'location_text' => $this->smartBin->locationText(),
                'latitude' => (float) $this->smartBin->latitude,
                'longitude' => (float) $this->smartBin->longitude,
                'condition' => $this->smartBin->relationLoaded('openOverflow') ? $this->smartBin->condition()->value : null,
                'fill_percentage' => $this->smartBin->last_reading_at ? $this->smartBin->current_fill_percentage : null,
                'last_reading_at' => $this->smartBin->last_reading_at?->toIso8601String(),
            ] : null),
            'reporters' => $this->whenLoaded('reporters', fn () => $this->reporters->sortBy('created_at')->values()->map(fn ($r) => [
                'id' => $r->id,
                'name' => $this->staff ? ($r->relationLoaded('user') ? $r->user?->name : null) : null,
                'note' => $r->note,
                'photo_url' => $files->photoUrl($r->photo_path),
                'distance_m' => $r->distance_m,
                'far_from_bin' => $r->far_from_bin,
                'created_at' => $r->created_at?->toIso8601String(),
            ])->all()),
            $this->mergeWhen($this->staff, fn () => [
                'reported_by' => $this->relationLoaded('reporter') ? $this->reporter?->name : null,
                'reviewed_by' => $this->relationLoaded('reviewer') ? $this->reviewer?->name : null,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
