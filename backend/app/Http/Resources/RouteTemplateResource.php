<?php

namespace App\Http\Resources;

use App\Models\RouteTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RouteTemplate */
class RouteTemplateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $point = fn (string $p) => $this->{"{$p}_latitude"} === null ? null : [
            'label' => $this->{"{$p}_label"}, 'latitude' => (float) $this->{"{$p}_latitude"}, 'longitude' => (float) $this->{"{$p}_longitude"},
        ];

        return [
            'id' => $this->id,
            'name' => $this->name,
            'weekdays' => array_map('intval', $this->weekdays ?? []),
            'time_slot' => $this->whenLoaded('timeSlot', fn () => $this->timeSlot ? ['id' => $this->timeSlot->id, 'name' => $this->timeSlot->name, 'window' => $this->timeSlot->window()] : null),
            'pickup_time_slot_id' => $this->pickup_time_slot_id,
            'preferred_collector' => $this->whenLoaded('preferredCollector', fn () => $this->preferredCollector ? ['id' => $this->preferredCollector->id, 'name' => $this->preferredCollector->user?->name] : null),
            'preferred_vehicle' => $this->whenLoaded('preferredVehicle', fn () => $this->preferredVehicle ? ['id' => $this->preferredVehicle->id, 'vehicle_code' => $this->preferredVehicle->vehicle_code] : null),
            'start_point' => $point('start'),
            'end_point' => $point('end'),
            'notes' => $this->notes,
            'is_active' => $this->is_active,
            'areas' => $this->whenLoaded('areas', fn () => $this->areas->map(fn ($a) => ['id' => $a->id, 'district' => $a->district, 'upazila' => $a->upazila, 'area' => $a->area])->values()),
            'routes_count' => $this->routes_count ?? null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
