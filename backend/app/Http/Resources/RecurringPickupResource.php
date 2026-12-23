<?php

namespace App\Http\Resources;

use App\Models\RecurringPickupSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RecurringPickupSchedule */
class RecurringPickupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'request_type' => $this->request_type?->value,
            'request_type_label' => $this->request_type?->label(),
            'recurrence_type' => $this->recurrence_type?->value,
            'recurrence_label' => $this->recurrence_type?->label(),
            'recurrence_interval' => $this->recurrence_interval,
            'preferred_weekday' => $this->preferred_weekday,
            'preferred_day_of_month' => $this->preferred_day_of_month,
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'next_scheduled_at' => $this->next_scheduled_at?->toDateString(),
            'estimated_quantity' => $this->estimated_quantity === null ? null : (float) $this->estimated_quantity,
            'quantity_unit' => $this->quantity_unit,
            'notes' => $this->notes,
            'address' => $this->whenLoaded('address', fn () => $this->address ? ['id' => $this->address->id, 'label' => $this->address->display_label, 'formatted_address' => $this->address->formatted] : null),
            'category' => $this->whenLoaded('category', fn () => $this->category ? ['id' => $this->category->id, 'name' => $this->category->name] : null),
            'item' => $this->whenLoaded('item', fn () => $this->item ? ['id' => $this->item->id, 'name' => $this->item->name] : null),
            'time_slot' => $this->whenLoaded('timeSlot', fn () => $this->timeSlot ? ['id' => $this->timeSlot->id, 'name' => $this->timeSlot->name, 'window' => $this->timeSlot->window()] : null),
            'recent_generations' => $this->whenLoaded('generations', fn () => $this->generations->take(10)->map(fn ($g) => [
                'scheduled_for' => $g->scheduled_for?->toDateString(),
                'status' => $g->generation_status?->value,
                'collection_request_id' => $g->collection_request_id,
                'message' => $g->error_message,
            ])->values()),
            'paused_at' => $this->paused_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
