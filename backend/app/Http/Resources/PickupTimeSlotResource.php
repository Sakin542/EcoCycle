<?php

namespace App\Http\Resources;

use App\Models\PickupTimeSlot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PickupTimeSlot */
class PickupTimeSlotResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'start_time' => substr((string) $this->start_time, 0, 5),
            'end_time' => substr((string) $this->end_time, 0, 5),
            'window' => $this->window(),
            'capacity' => $this->capacity,
            'operating_days' => array_map('intval', $this->operating_days ?? []),
            'service_districts' => $this->service_districts ?? [],
            'is_active' => $this->is_active,
            'sort_order' => $this->sort_order,
        ];
    }
}
