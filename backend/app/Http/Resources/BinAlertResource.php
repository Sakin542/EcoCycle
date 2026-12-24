<?php

namespace App\Http\Resources;

use App\Models\SmartBinAlert;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A smart bin alert (STEP 16). Severity always comes with its word and an icon. @mixin SmartBinAlert */
class BinAlertResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $bin = $this->relationLoaded('smartBin') ? $this->smartBin : null;

        return [
            'id' => $this->id,
            'type' => $this->type?->value,
            'type_label' => $this->type?->label(),
            'severity' => $this->severity?->value,
            'severity_label' => $this->severity?->label(),
            'severity_icon' => match ($this->severity?->value) {
                'critical' => '⚠',
                'warning' => '!',
                default => 'ℹ',
            },
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'title' => $this->title,
            'details' => $this->details,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'level_at_open' => $this->level_at_open,
            'opened_at' => $this->opened_at?->toIso8601String(),
            'age_minutes' => $this->opened_at ? (int) $this->opened_at->diffInMinutes($this->resolved_at ?? now()) : null,
            'acknowledged_at' => $this->acknowledged_at?->toIso8601String(),
            'acknowledged_by' => $this->whenLoaded('acknowledger', fn () => $this->acknowledger?->name),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'resolved_by' => $this->resolved_at ? ($this->resolved_by ? ($this->relationLoaded('resolver') ? $this->resolver?->name : 'Staff') : 'Automatic') : null,
            'resolution_note' => $this->resolution_note,
            'bin' => $bin ? [
                'id' => $bin->id,
                'bin_code' => $bin->bin_code,
                'name' => $bin->name,
                'location_text' => $bin->locationText(),
                'status' => $bin->status?->value,
                'fill_percentage' => $bin->last_reading_at ? $bin->current_fill_percentage : null,
                'last_reading_at' => $bin->last_reading_at?->toIso8601String(),
                'latitude' => (float) $bin->latitude,
                'longitude' => (float) $bin->longitude,
                'active_task' => $bin->relationLoaded('activeTask') && $bin->activeTask ? [
                    'id' => $bin->activeTask->id, 'task_code' => $bin->activeTask->task_code,
                    'status' => $bin->activeTask->status?->value, 'status_label' => $bin->activeTask->status?->label(),
                    'priority' => $bin->activeTask->priority?->value,
                ] : null,
            ] : null,
            'can' => [
                'acknowledge' => $this->status?->value === 'open',
                'resolve' => $this->status?->value !== 'resolved',
            ],
        ];
    }
}
