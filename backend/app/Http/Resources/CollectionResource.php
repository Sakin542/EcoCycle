<?php

namespace App\Http\Resources;

use App\Models\Collection;
use App\Services\CollectionAssignmentService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One collection run (STEP 10). Residents see the collector's name and the vehicle;
 * staff and the collector also see contact details and the assignment history.
 *
 * @mixin Collection
 */
class CollectionResource extends JsonResource
{
    private bool $staff = false;

    public function forStaff(bool $on = true): static
    {
        $this->staff = $on;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->collection_status?->value,
            'status_label' => $this->collection_status?->label(),
            'scheduled_date' => $this->scheduled_date?->toDateString(),
            'time_slot' => $this->whenLoaded('timeSlot', fn () => $this->timeSlot ? ['id' => $this->timeSlot->id, 'name' => $this->timeSlot->name, 'window' => $this->timeSlot->window()] : null),
            'collector' => $this->whenLoaded('collector', fn () => $this->collector ? ['id' => $this->collector->id, 'name' => $this->collector->user?->name]
                + ($this->staff ? ['phone' => $this->collector->user?->phone, 'employee_code' => $this->collector->employee_code] : []) : null),
            'vehicle' => $this->whenLoaded('vehicle', fn () => $this->vehicle ? [
                'id' => $this->vehicle->id,
                'vehicle_code' => $this->vehicle->vehicle_code,
                'vehicle_type' => $this->vehicle->vehicle_type?->value,
            ] + ($this->staff ? ['registration_number' => $this->vehicle->registration_number, 'capacity' => (float) $this->vehicle->capacity] : []) : null),
            'assigned_at' => $this->assigned_at?->toIso8601String(),
            'en_route_at' => $this->en_route_at?->toIso8601String(),
            'arrived_at' => $this->arrived_at?->toIso8601String(),
            'collecting_at' => $this->collecting_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'failed_at' => $this->failed_at?->toIso8601String(),
            'actual_collection_date' => $this->actual_collection_date?->toIso8601String(),
            'actual_weight' => $this->actual_weight === null ? null : (float) $this->actual_weight,
            'actual_quantity' => $this->actual_quantity === null ? null : (float) $this->actual_quantity,
            'notes' => $this->notes,
            'failure_reason' => $this->failure_reason,
            'proof_image_url' => app(CollectionAssignmentService::class)->proofUrl($this->resource),
            'proof_latitude' => $this->proof_latitude === null ? null : (float) $this->proof_latitude,
            'proof_longitude' => $this->proof_longitude === null ? null : (float) $this->proof_longitude,
            // STEP 11: staff check of the proof photo.
            'proof_check' => $this->verification_status ? [
                'status' => $this->verification_status->value,
                'note' => $this->verification_note,
                'verified_at' => $this->verified_at?->toIso8601String(),
                'verified_by' => $this->staff && $this->relationLoaded('verifier') ? $this->verifier?->name : null,
                // Automatic checks run on upload: passed | needs_review, with each check's result.
                'auto' => $this->proof_checks,
            ] : null,
            'tracking' => $this->whenLoaded('trackingEvents', fn () => $this->trackingEvents->map(fn ($t) => [
                'status' => $t->status?->value,
                'recorded_at' => $t->recorded_at?->toIso8601String(),
            ])->values()),
            'request' => $this->whenLoaded('collectionRequest', fn () => $this->collectionRequest ? (new CollectionRequestResource($this->collectionRequest))->forCollector()->resolve($request) : null),
            $this->mergeWhen($this->staff, fn () => [
                'assignments' => $this->whenLoaded('assignments', fn () => $this->assignments->map(fn ($a) => [
                    'id' => $a->id,
                    'collector' => $a->collector?->user?->name,
                    'vehicle' => $a->vehicle?->vehicle_code,
                    'assigned_by' => $a->assigner?->name,
                    'assigned_at' => $a->assigned_at?->toIso8601String(),
                    'unassigned_at' => $a->unassigned_at?->toIso8601String(),
                    'status' => $a->assignment_status?->value,
                    'notes' => $a->notes,
                ])->values()),
            ]),
            'can' => [
                'next_statuses' => array_map(fn ($s) => ['value' => $s->value, 'label' => $s->label()], $this->collection_status?->collectorNextStatuses() ?? []),
                // Collected needs weight + photo through POST .../complete; also used to resend a rejected proof.
                'complete' => in_array($this->collection_status?->value, ['en_route', 'arrived', 'collecting'], true),
                'resubmit_proof' => $this->verification_status?->value === 'rejected',
                'start' => in_array($this->collection_status?->value, ['assigned', 'scheduled'], true)
                    && (! $this->scheduled_date || $this->scheduled_date->toDateString() <= now(config('ecocycle.collection.timezone'))->toDateString()),
            ],
        ];
    }
}
