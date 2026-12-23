<?php

namespace App\Http\Resources;

use App\Models\VehicleUsageLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin VehicleUsageLog */
class VehicleUsageLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $distance = $this->start_odometer_km !== null && $this->end_odometer_km !== null ? round((float) $this->end_odometer_km - (float) $this->start_odometer_km, 1) : null;

        return [
            'id' => $this->id,
            'vehicle_id' => $this->vehicle_id,
            'collector' => $this->whenLoaded('collector', fn () => $this->collector ? ['id' => $this->collector->id, 'name' => $this->collector->user?->name] : null),
            'started_at' => $this->started_at?->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'start_odometer_km' => $this->start_odometer_km === null ? null : (float) $this->start_odometer_km,
            'end_odometer_km' => $this->end_odometer_km === null ? null : (float) $this->end_odometer_km,
            'distance_km' => $distance,
            'purpose' => $this->purpose?->value,
            'notes' => $this->notes,
            'in_progress' => $this->ended_at === null && $this->voided_at === null,
            'voided' => $this->voided_at !== null,
            'voided_at' => $this->voided_at?->toIso8601String(),
            'void_reason' => $this->void_reason,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'can_correct' => $this->voided_at === null && $this->created_by === $request->user()?->id
                && $this->created_at?->gt(now()->subHours((int) config('ecocycle.vehicles.log_correction_hours'))),
        ];
    }
}
