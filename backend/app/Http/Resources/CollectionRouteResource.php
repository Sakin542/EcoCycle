<?php

namespace App\Http\Resources;

use App\Enums\RouteStatus;
use App\Models\CollectionRoute;
use App\Services\Routing\CollectionRouteService;
use App\Services\Routing\CollectorRouteService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A collection route (STEP 13). Staff see everything, including the live position. The
 * collector (forCollector) sees their own stops with what is needed at each door.
 * Distances and times are estimates.
 *
 * @mixin CollectionRoute
 */
class CollectionRouteResource extends JsonResource
{
    private string $view = 'staff';

    public function forCollector(): static
    {
        $this->view = 'collector';

        return $this;
    }

    public function toArray(Request $request): array
    {
        $staff = $this->view === 'staff';
        $point = fn (string $p) => $this->{"{$p}_latitude"} === null ? null : [
            'label' => $this->{"{$p}_label"},
            'latitude' => (float) $this->{"{$p}_latitude"},
            'longitude' => (float) $this->{"{$p}_longitude"},
        ];

        return [
            'id' => $this->id,
            'route_code' => $this->route_code,
            'name' => $this->name,
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'service_date' => $this->service_date?->toDateString(),
            'time_slot' => $this->whenLoaded('timeSlot', fn () => $this->timeSlot ? ['id' => $this->timeSlot->id, 'name' => $this->timeSlot->name, 'window' => $this->timeSlot->window()] : null),
            'collector' => $this->whenLoaded('collector', fn () => $this->collector ? ['id' => $this->collector->id, 'name' => $this->collector->user?->name, 'employee_code' => $this->collector->employee_code] : null),
            'vehicle' => $this->whenLoaded('vehicle', fn () => $this->vehicle ? ['id' => $this->vehicle->id, 'vehicle_code' => $this->vehicle->vehicle_code, 'vehicle_type' => $this->vehicle->vehicle_type?->value, 'capacity' => (float) $this->vehicle->capacity] : null),
            'start_point' => $point('start'),
            'end_point' => $point('end'),
            'planned_start_at' => $this->planned_start_at?->toIso8601String(),
            'planned_distance_km' => $this->planned_distance_km === null ? null : (float) $this->planned_distance_km,
            'planned_minutes' => $this->planned_minutes,
            'estimate_note' => 'Estimates: straight-line distance × '.config('ecocycle.routes.road_factor').' at '.config('ecocycle.routes.average_speed_kmh').' km/h, not real roads or traffic.',
            'assigned_at' => $this->assigned_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'notes' => $this->notes,
            'location_sharing' => $this->location_consent_at !== null,
            'stops_count' => $this->stops_count ?? ($this->relationLoaded('stops') ? $this->stops->count() : null),
            'done_stops_count' => $this->done_stops_count ?? null,
            'skipped_stops_count' => $this->skipped_stops_count ?? null,
            'stops' => $this->whenLoaded('stops', fn () => $this->stops->map(fn ($s) => (new RouteStopResource($s))->view($this->view)->resolve($request))->values()),
            'progress' => $this->whenLoaded('stops', fn () => app(CollectionRouteService::class)->progress($this->resource)),
            $this->mergeWhen($staff, fn () => [
                'template' => $this->whenLoaded('template', fn () => $this->template ? ['id' => $this->template->id, 'name' => $this->template->name] : null),
                'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
                'assigned_by' => $this->whenLoaded('assigner', fn () => $this->assigner?->name),
                'live_position' => $this->whenLoaded('livePosition', fn () => app(CollectorRouteService::class)->livePosition($this->resource)),
            ]),
            'can' => [
                'edit' => $staff && $this->status?->isEditable(),
                'reorder' => $staff && $this->status?->isActive(),
                'assign' => $staff && $this->status?->isEditable(),
                'cancel' => $staff && $this->status?->isActive(),
                'start' => ! $staff && $this->status === RouteStatus::Assigned
                    && $this->service_date?->toDateString() <= now(config('ecocycle.collection.timezone'))->toDateString(),
                'finish' => ! $staff && $this->status === RouteStatus::InProgress,
                'share_location' => ! $staff && $this->status === RouteStatus::InProgress,
            ],
        ];
    }
}
