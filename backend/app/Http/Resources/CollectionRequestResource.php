<?php

namespace App\Http\Resources;

use App\Models\CollectionRequest;
use App\Models\CollectionStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A pickup request (STEP 10). Three views:
 *  - resident: their own data and progress; staff names shown as "EcoCycle team";
 *  - staff (forStaff): resident contact, full history with names, assignment history;
 *  - collector (forCollector): what is needed at the door, never the resident's email.
 *
 * @mixin CollectionRequest
 */
class CollectionRequestResource extends JsonResource
{
    private string $view = 'resident';

    public function forStaff(): static
    {
        $this->view = 'staff';

        return $this;
    }

    public function forCollector(): static
    {
        $this->view = 'collector';

        return $this;
    }

    public function toArray(Request $request): array
    {
        $staff = $this->view === 'staff';
        $isOwner = $request->user()?->id === $this->user_id;

        return [
            'id' => $this->id,
            'request_code' => $this->request_code,
            'request_type' => $this->request_type?->value,
            'request_type_label' => $this->request_type?->label(),
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'category' => $this->whenLoaded('category', fn () => $this->category ? ['id' => $this->category->id, 'name' => $this->category->name, 'slug' => $this->category->slug, 'icon' => $this->category->icon] : null),
            'item' => $this->whenLoaded('item', fn () => $this->item ? ['id' => $this->item->id, 'name' => $this->item->name] : null),
            'waste_description' => $this->waste_description,
            'estimated_quantity' => $this->estimated_quantity === null ? null : (float) $this->estimated_quantity,
            'quantity_unit' => $this->quantity_unit,
            'requested_date' => $this->requested_date?->toDateString(),
            'time_slot' => $this->whenLoaded('timeSlot', fn () => $this->timeSlot ? ['id' => $this->timeSlot->id, 'name' => $this->timeSlot->name, 'window' => $this->timeSlot->window()] : null),
            'special_instructions' => $this->notes,
            'address' => $this->whenLoaded('address', fn () => $this->address ? [
                'id' => $this->address->id,
                'formatted_address' => $this->address->formatted,
                'district' => $this->address->district,
                'area' => $this->address->area,
                'latitude' => $this->address->latitude === null ? null : (float) $this->address->latitude,
                'longitude' => $this->address->longitude === null ? null : (float) $this->address->longitude,
            ] + ($this->view !== 'collector' ? ['label' => $this->address->display_label] : []) : null),
            'waste_report' => $this->whenLoaded('wasteReport', fn () => $this->wasteReport ? ['id' => $this->wasteReport->id, 'reference_number' => $this->wasteReport->reference_number] : null),
            'recurring_pickup_schedule_id' => $this->recurring_pickup_schedule_id,
            'rejection_reason' => $this->rejection_reason,
            'cancellation_reason' => $this->cancellation_reason,
            'reschedule_count' => $this->reschedule_count,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'collection' => $this->whenLoaded('latestCollection', fn () => $this->latestCollection ? (new CollectionResource($this->latestCollection))->forStaff($staff)->resolve($request) : null),
            'collections' => $this->whenLoaded('collections', fn () => $this->collections->map(fn ($c) => (new CollectionResource($c))->forStaff($staff)->resolve($request))->values()),
            'status_history' => $this->whenLoaded('statusHistory', fn () => $this->statusHistory->map(fn (CollectionStatusHistory $h) => [
                'id' => $h->id,
                'event' => $h->event,
                'old_status' => $h->old_status,
                'new_status' => $h->new_status,
                'notes' => $h->notes,
                'collection_id' => $h->collection_id,
                'created_at' => $h->created_at?->toIso8601String(),
            ] + ($staff ? ['changed_by' => $h->changedBy ? ['id' => $h->changedBy->id, 'name' => $h->changedBy->name] : null]
                : ['changed_by_label' => $h->changed_by === null ? 'System' : ($h->changed_by === $this->user_id ? 'You' : 'EcoCycle team')]))->values()),
            'missed_pickup_reports' => $this->whenLoaded('missedPickupReports', fn () => MissedPickupResource::collection($this->missedPickupReports)->resolve($request)),
            'can' => [
                'edit' => $isOwner && $this->status?->residentCanChange(),
                'cancel' => $isOwner && $this->status?->residentCanCancel(),
            ],
            $this->mergeWhen($staff, fn () => [
                'resident' => $this->whenLoaded('user', fn () => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name, 'email' => $this->user->email, 'phone' => $this->user->phone] : null),
                'approved_by' => $this->whenLoaded('approver', fn () => $this->approver ? ['id' => $this->approver->id, 'name' => $this->approver->name] : null),
                'staff_next_statuses' => array_map(fn ($s) => ['value' => $s->value, 'label' => $s->label()], $this->status?->staffNextStatuses() ?? []),
                'requires_vehicle' => $this->request_type?->requiresVehicle(),
                'allowed_vehicle_types' => array_map(fn ($t) => $t->value, $this->request_type?->allowedVehicleTypes() ?? []),
            ]),
            // The phone only while the pickup is still open (STEP 11); the name always.
            $this->mergeWhen($this->view === 'collector', fn () => [
                'resident' => $this->whenLoaded('user', fn () => $this->user ? ['name' => $this->user->name]
                    + (in_array($this->status?->value, ['scheduled', 'assigned', 'in_progress'], true) ? ['phone' => $this->user->phone] : []) : null),
            ]),
        ];
    }
}
