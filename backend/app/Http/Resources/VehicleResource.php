<?php

namespace App\Http\Resources;

use App\Models\Vehicle;
use App\Services\VehicleService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A vehicle for staff (STEP 12). forCollector() is the collector's own view: no notes,
 * no purchase details. Computed parts (document_summary, next_service, availability)
 * come from VehicleService::decorate().
 *
 * @mixin Vehicle
 */
class VehicleResource extends JsonResource
{
    private bool $collector = false;

    public function forCollector(): static
    {
        $this->collector = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $assignment = $this->relationLoaded('currentAssignment') ? $this->currentAssignment : null;

        return [
            'id' => $this->id,
            'vehicle_code' => $this->vehicle_code,
            'registration_number' => $this->registration_number,
            'vehicle_type' => $this->vehicle_type?->value,
            'brand' => $this->brand,
            'model' => $this->model,
            'manufacture_year' => $this->manufacture_year,
            'colour' => $this->colour,
            'energy_type' => $this->energy_type?->value,
            'energy_label' => $this->energy_type?->label(),
            'fuel_unit' => $this->energy_type?->unit()?->value,
            'is_manual' => $this->isManual(),
            'capacity_kg' => (float) $this->capacity,
            'volume_capacity_m3' => $this->volume_capacity_m3 === null ? null : (float) $this->volume_capacity_m3,
            'odometer_km' => $this->odometer_km === null ? null : (float) $this->odometer_km,
            'status' => $this->current_status?->value,
            'archived' => $this->trashed(),
            'archived_at' => $this->deleted_at?->toIso8601String(),
            'retired_at' => $this->retired_at?->toIso8601String(),
            'retired_reason' => $this->retired_reason,
            'photo_url' => app(VehicleService::class)->photoUrl($this->resource),
            'current_collector' => $assignment ? [
                'id' => $assignment->collector_id,
                'name' => $assignment->collector?->user?->name,
                'employee_code' => $assignment->collector?->employee_code,
                'since' => $assignment->assigned_at?->toIso8601String(),
            ] : null,
            'documents' => $this->resource->computed['document_summary'] ?? null,
            'next_service' => $this->resource->computed['next_service'] ?? null,
            'availability' => $this->resource->computed['availability'] ?? null,
            $this->mergeWhen(! $this->collector, fn () => [
                'chassis_number' => $this->chassis_number,
                'purchase_date' => $this->purchase_date?->toDateString(),
                'notes' => $this->notes,
                'created_at' => $this->created_at?->toIso8601String(),
            ]),
        ];
    }
}
