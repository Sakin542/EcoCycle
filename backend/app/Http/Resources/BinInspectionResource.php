<?php

namespace App\Http\Resources;

use App\Models\SmartBinInspection;
use App\Services\SmartBins\BinInspectionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SmartBinInspection */
class BinInspectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $overdue = $this->resource->isOverdue();

        return [
            'id' => $this->id,
            'status' => $this->status?->value,
            'status_label' => $overdue ? 'Overdue' : $this->status?->label(),
            'overdue' => $overdue,
            'due_on' => $this->due_on?->toDateString(),
            'inspected_at' => $this->inspected_at?->toIso8601String(),
            'inspected_by' => $this->whenLoaded('inspector', fn () => $this->inspector?->name),
            'fill_percentage' => $this->fill_percentage,
            'checklist' => $this->checklist,
            'result' => $this->result?->value,
            'result_label' => $this->result?->label(),
            'notes' => $this->notes,
            'photo_url' => app(BinInspectionService::class)->photoUrl($this->resource),
            'problem_report_id' => $this->problem_report_id,
            'cleaning_suggested' => $this->cleaning_suggested,
            'maintenance_record_id' => $this->maintenance_record_id,
            'every_days' => $this->whenLoaded('schedule', fn () => $this->schedule?->every_days),
            'collector' => $this->whenLoaded('schedule', fn () => $this->schedule?->relationLoaded('collector') && $this->schedule->collector
                ? ['id' => $this->schedule->collector->id, 'name' => $this->schedule->collector->relationLoaded('user') ? $this->schedule->collector->user?->name : null] : null),
            'bin' => $this->whenLoaded('smartBin', fn () => $this->smartBin ? [
                'id' => $this->smartBin->id,
                'bin_code' => $this->smartBin->bin_code,
                'name' => $this->smartBin->name,
                'location_text' => $this->smartBin->locationText(),
                'latitude' => (float) $this->smartBin->latitude,
                'longitude' => (float) $this->smartBin->longitude,
                'status' => $this->smartBin->status?->value,
            ] : null),
        ];
    }
}
