<?php

namespace App\Http\Resources;

use App\Models\VehicleFuelLog;
use App\Services\VehicleDocumentService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin VehicleFuelLog */
class VehicleFuelLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vehicle_id' => $this->vehicle_id,
            'collector' => $this->whenLoaded('collector', fn () => $this->collector ? ['id' => $this->collector->id, 'name' => $this->collector->user?->name] : null),
            'filled_at' => $this->filled_at?->toIso8601String(),
            'energy_type' => $this->energy_type?->value,
            'quantity' => (float) $this->quantity,
            'unit' => $this->unit?->value,
            'unit_price' => (float) $this->unit_price,
            'total_cost' => (float) $this->total_cost,
            'odometer_km' => $this->odometer_km === null ? null : (float) $this->odometer_km,
            'is_full_tank' => $this->is_full_tank,
            'km_per_unit' => $this->resource->kmPerUnit,
            'station' => $this->station,
            'notes' => $this->notes,
            'receipt_url' => app(VehicleDocumentService::class)->link($this->receipt_path),
            'voided' => $this->voided_at !== null,
            'voided_at' => $this->voided_at?->toIso8601String(),
            'void_reason' => $this->void_reason,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'can_correct' => $this->canCorrect($request),
        ];
    }

    private function canCorrect(Request $request): bool
    {
        return $this->voided_at === null && $this->created_by === $request->user()?->id
            && $this->created_at?->gt(now()->subHours((int) config('ecocycle.vehicles.log_correction_hours')));
    }
}
