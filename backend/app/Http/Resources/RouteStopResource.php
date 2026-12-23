<?php

namespace App\Http\Resources;

use App\Models\CollectionRouteStop;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One route stop (STEP 13), with its pickup. The collector view shows what is needed at the
 * door (address, instructions, waste, resident name and phone while open); never the email.
 *
 * @mixin CollectionRouteStop
 */
class RouteStopResource extends JsonResource
{
    private string $view = 'staff';

    public function view(string $view): static
    {
        $this->view = $view;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $r = $this->relationLoaded('collectionRequest') ? $this->collectionRequest : null;
        $pickup = $r ? ($this->view === 'collector' ? (new CollectionRequestResource($r))->forCollector() : (new CollectionRequestResource($r))->forStaff())->resolve($request) : null;
        $run = $this->relationLoaded('run') ? $this->run : null;
        $located = $this->latitude !== null && $this->longitude !== null;

        return [
            'id' => $this->id,
            'position' => $this->position,
            'stop_type' => $this->stop_type?->value,
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'latitude' => $located ? (float) $this->latitude : null,
            'longitude' => $located ? (float) $this->longitude : null,
            'location_missing' => ! $located,
            'navigate_url' => $located ? "https://www.google.com/maps/dir/?api=1&destination={$this->latitude},{$this->longitude}" : null,
            'planned_arrival_at' => $this->planned_arrival_at?->toIso8601String(),
            'service_minutes' => $this->service_minutes,
            'arrived_at' => $this->arrived_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'skip_reason' => $this->skip_reason,
            'pickup' => $pickup ? array_intersect_key($pickup, array_flip([
                'id', 'request_code', 'request_type', 'request_type_label', 'status', 'status_label', 'category', 'item', 'waste_description',
                'estimated_quantity', 'quantity_unit', 'requested_date', 'time_slot', 'special_instructions', 'address', 'resident',
            ])) : null,
            'run' => $run ? [
                'id' => $run->id,
                'status' => $run->collection_status?->value,
                'status_label' => $run->collection_status?->label(),
                'actual_weight' => $run->actual_weight === null ? null : (float) $run->actual_weight,
                'failure_reason' => $run->failure_reason,
                'proof_status' => $run->verification_status?->value,
                'proof_note' => $run->verification_note,
            ] : null,
        ];
    }
}
