<?php

namespace App\Http\Resources;

use App\Models\VehicleMaintenanceRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin VehicleMaintenanceRecord */
class VehicleMaintenanceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vehicle_id' => $this->vehicle_id,
            'type' => $this->type?->value,
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status?->value,
            'scheduled_for' => $this->scheduled_for?->toDateString(),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'odometer_km' => $this->odometer_km === null ? null : (float) $this->odometer_km,
            'workshop' => $this->workshop,
            'cost' => $this->cost === null ? null : (float) $this->cost,
            'next_due_on' => $this->next_due_on?->toDateString(),
            'next_due_km' => $this->next_due_km === null ? null : (float) $this->next_due_km,
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
