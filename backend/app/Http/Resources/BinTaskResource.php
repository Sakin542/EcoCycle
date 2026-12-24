<?php

namespace App\Http\Resources;

use App\Models\SmartBinCollectionTask;
use App\Services\SmartBins\Alerts\BinTaskService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A bin collection task (STEP 16). Loads are estimates and say so. @mixin SmartBinCollectionTask */
class BinTaskResource extends JsonResource
{
    private bool $staff = true;

    public function forCollector(): static
    {
        $this->staff = false;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $bin = $this->relationLoaded('smartBin') ? $this->smartBin : null;
        $status = $this->status;

        return [
            'id' => $this->id,
            'task_code' => $this->task_code,
            'status' => $status?->value,
            'status_label' => $status?->label(),
            'priority' => $this->priority?->value,
            'priority_label' => $this->priority?->label(),
            'reason' => $this->reason,
            'created_automatically' => $this->created_automatically,
            'due_at' => $this->due_at?->toIso8601String(),
            'overdue' => $status?->isActive() && $this->due_at?->isPast(),
            'planned_date' => $this->planned_date?->toDateString(),
            'time_slot' => $this->whenLoaded('timeSlot', fn () => $this->timeSlot ? ['id' => $this->timeSlot->id, 'name' => $this->timeSlot->name, 'window' => $this->timeSlot->window()] : null),
            'collector' => $this->whenLoaded('collector', fn () => $this->collector ? ['id' => $this->collector->id, 'name' => $this->collector->relationLoaded('user') ? $this->collector->user?->name : null] : null),
            'vehicle' => $this->whenLoaded('vehicle', fn () => $this->vehicle ? ['id' => $this->vehicle->id, 'vehicle_code' => $this->vehicle->vehicle_code, 'capacity_kg' => (float) $this->vehicle->capacity] : null),
            'route' => $this->whenLoaded('routeStop', fn () => $this->routeStop && $this->routeStop->relationLoaded('route') && $this->routeStop->route ? [
                'id' => $this->routeStop->route->id, 'route_code' => $this->routeStop->route->route_code, 'status' => $this->routeStop->route->status?->value, 'position' => $this->routeStop->position,
            ] : null),
            'level_before' => $this->level_before,
            'estimated_load_kg' => $this->estimated_load_kg,
            'load_is_estimate' => true,
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'collected_weight' => $this->collected_weight,
            'proof_photo_url' => app(BinTaskService::class)->photoUrl($this->resource),
            'failure_reason' => $this->failure_reason,
            'failed_at' => $this->failed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'notes' => $this->notes,
            'alert' => $this->whenLoaded('alert', fn () => $this->alert ? ['id' => $this->alert->id, 'type' => $this->alert->type?->value, 'severity' => $this->alert->severity?->value, 'status' => $this->alert->status?->value, 'title' => $this->alert->title] : null),
            'bin' => $bin ? [
                'id' => $bin->id,
                'bin_code' => $bin->bin_code,
                'name' => $bin->name,
                'location_text' => $bin->locationText(),
                'latitude' => (float) $bin->latitude,
                'longitude' => (float) $bin->longitude,
                'capacity_litres' => (float) $bin->capacity,
                'fill_percentage' => $bin->last_reading_at ? $bin->current_fill_percentage : null,
                'condition' => $bin->relationLoaded('openOverflow') ? $bin->condition()->value : null,
                'category' => $bin->relationLoaded('category') ? $bin->category?->name : null,
                'navigate_url' => "https://www.google.com/maps/dir/?api=1&destination={$bin->latitude},{$bin->longitude}",
            ] : null,
            $this->mergeWhen($this->staff, fn () => [
                'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name ?? 'Automatic'),
                'approved_by' => $this->whenLoaded('approver', fn () => $this->approver?->name),
                'approved_at' => $this->approved_at?->toIso8601String(),
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
            'can' => [
                'approve' => $status?->value === 'pending',
                'plan' => in_array($status?->value, ['approved', 'planned', 'failed'], true),
                'cancel' => $status?->notStarted() ?? false,
                'start' => $status?->value === 'planned',
                'complete' => in_array($status?->value, ['planned', 'in_progress'], true),
                'fail' => in_array($status?->value, ['planned', 'in_progress'], true),
            ],
        ];
    }
}
