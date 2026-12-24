<?php

namespace App\Http\Resources;

use App\Models\SmartBin;
use App\Services\SmartBins\Estimation\FillEstimateService;
use App\Services\SmartBins\SmartBinService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A smart bin (STEP 14). Its location is its own (never an address of a person). Staff also
 * see device details, notes and the photo; collectors see what they need at the bin.
 * `last_reading_at` is null when nobody has entered a level yet ("No reading yet").
 *
 * @mixin SmartBin
 */
class SmartBinResource extends JsonResource
{
    private bool $staff = true;

    private ?int $distance = null;

    /** Metres from the collector (the "nearby" list). */
    public function withDistance(?int $meters): static
    {
        $this->distance = $meters;

        return $this;
    }

    public function forCollector(): static
    {
        $this->staff = false;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $condition = $this->resource->condition();

        return [
            'id' => $this->id,
            'bin_code' => $this->bin_code,
            'name' => $this->name,
            'bin_type' => $this->bin_type?->value,
            'bin_type_label' => $this->bin_type?->label(),
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'condition' => $condition->value,
            'condition_label' => $condition->label(),
            'fill_percentage' => $this->last_reading_at ? $this->current_fill_percentage : null,
            'last_reading_at' => $this->last_reading_at?->toIso8601String(),
            'last_emptied_at' => $this->last_emptied_at?->toIso8601String(),
            'capacity_litres' => (float) $this->capacity,
            'category' => $this->whenLoaded('category', fn () => $this->category ? ['id' => $this->category->id, 'name' => $this->category->name, 'slug' => $this->category->slug] : null),
            'latitude' => (float) $this->latitude,
            'longitude' => (float) $this->longitude,
            'division' => $this->division,
            'district' => $this->district,
            'upazila' => $this->upazila,
            'area' => $this->area,
            'location_note' => $this->location_note,
            'location_text' => $this->resource->locationText(),
            'open_overflow' => $this->whenLoaded('openOverflow', fn () => $this->openOverflow ? [
                'id' => $this->openOverflow->id,
                'cause' => $this->openOverflow->cause?->value,
                'started_at' => $this->openOverflow->started_at?->toIso8601String(),
                'highest_level' => $this->openOverflow->highest_level,
            ] : null),
            'open_problems_count' => array_key_exists('open_problems_count', $this->resource->getAttributes()) ? (int) $this->open_problems_count : null,
            'distance_m' => $this->distance,
            // STEP 15: from last_reading_at only (NULL when not tracked: maintenance, inactive, archived).
            'freshness' => $this->resource->freshness()?->value,
            'freshness_label' => $this->resource->freshness()?->label(),
            'update_limit_hours' => $this->resource->updateLimitHours(),
            // STEP 15: an estimate, never a reading (shown apart, with the word "Estimated").
            'estimate' => $this->whenLoaded('fillEstimate', fn () => app(FillEstimateService::class)->present($this->resource, $this->fillEstimate)),
            'waiting_reports_count' => $this->whenLoaded('openProblems', fn () => $this->openProblems->filter(fn ($p) => $p->awaitingReview())->sum('reporter_count')),
            $this->mergeWhen($this->staff, fn () => [
                'manufacturer' => $this->manufacturer,
                'model' => $this->model,
                'serial_number' => $this->serial_number,
                'installed_at' => $this->installed_at?->toDateString(),
                'notes' => $this->notes,
                'photo_url' => app(SmartBinService::class)->photoUrl($this->resource),
                'archived' => $this->trashed(),
                'archived_at' => $this->deleted_at?->toIso8601String(),
                'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
                'created_at' => $this->created_at?->toIso8601String(),
            ]),
            'can' => [
                'record_level' => ! $this->trashed() && $this->status?->value !== 'inactive',
                'mark_emptied' => ! $this->trashed() && $this->status?->value !== 'inactive',
            ],
        ];
    }
}
