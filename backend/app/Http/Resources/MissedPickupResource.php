<?php

namespace App\Http\Resources;

use App\Enums\PermissionSlug;
use App\Models\MissedPickupReport;
use App\Services\MissedPickupService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin MissedPickupReport */
class MissedPickupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $staff = (bool) $request->user()?->hasPermission(PermissionSlug::PickupsManage);

        return [
            'id' => $this->id,
            'collection_request_id' => $this->collection_request_id,
            'collection_id' => $this->collection_id,
            'reason' => $this->reason?->value,
            'reason_label' => $this->reason?->label(),
            'description' => $this->description,
            'image_url' => app(MissedPickupService::class)->imageUrl($this->resource),
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'review_notes' => $this->review_notes,
            'resolution_notes' => $this->resolution_notes,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'reported_at' => $this->created_at?->toIso8601String(),
            'request' => $this->whenLoaded('collectionRequest', fn () => $this->collectionRequest ? [
                'id' => $this->collectionRequest->id,
                'request_code' => $this->collectionRequest->request_code,
                'status' => $this->collectionRequest->status?->value,
                'status_label' => $this->collectionRequest->status?->label(),
                'requested_date' => $this->collectionRequest->requested_date?->toDateString(),
                'time_slot' => $this->collectionRequest->relationLoaded('timeSlot') && $this->collectionRequest->timeSlot ? $this->collectionRequest->timeSlot->name.' '.$this->collectionRequest->timeSlot->window() : null,
                'category' => $this->collectionRequest->relationLoaded('category') ? $this->collectionRequest->category?->name : null,
                'district' => $this->collectionRequest->relationLoaded('address') ? $this->collectionRequest->address?->district : null,
            ] : null),
            $this->mergeWhen($staff, fn () => [
                'resident' => $this->whenLoaded('user', fn () => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name, 'phone' => $this->user->phone] : null),
                'reviewed_by' => $this->whenLoaded('reviewer', fn () => $this->reviewer ? ['id' => $this->reviewer->id, 'name' => $this->reviewer->name] : null),
            ]),
            'is_active' => $this->status?->isActive(),
        ];
    }
}
