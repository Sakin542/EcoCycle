<?php

namespace App\Http\Resources;

use App\Enums\PermissionSlug;
use App\Models\RecyclingCenter;
use App\Services\RecyclingCenters\CenterCapacityService;
use App\Services\RecyclingCenters\CenterHoursService;
use App\Services\RecyclingCenters\CenterReviewService;
use App\Services\RecyclingCenterService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A center for its manager and for admins (STEP 17): everything, with capacity use, hours,
 * materials, verification and changes waiting. License warnings only for admins.
 *
 * @mixin RecyclingCenter
 */
class RecyclingCenterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $admin = $request->user()?->hasPermission(PermissionSlug::RecyclingCentersManage) ?? false;
        $service = app(RecyclingCenterService::class);

        return [
            'id' => $this->id,
            'center_code' => $this->center_code,
            'name' => $this->name,
            'description' => $this->description,
            'registration_number' => $this->registration_number,
            'license_number' => $this->license_number,
            'license_expires_on' => $this->license_expires_on?->toDateString(),
            'license_file_url' => $service->link($this->license_file_path),
            'license_warning' => $admin ? $service->licenseWarning($this->resource) : null,
            'contact_person' => $this->contact_person,
            'phone' => $this->phone,
            'email' => $this->email,
            'website' => $this->website,
            'division' => $this->division,
            'district' => $this->district,
            'upazila' => $this->upazila,
            'area' => $this->area,
            'street_address' => $this->street_address,
            'location_text' => $this->resource->locationText(),
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'processing_capacity' => (float) $this->processing_capacity,
            'storage_capacity_kg' => $this->storage_capacity_kg !== null ? (float) $this->storage_capacity_kg : null,
            'status' => $this->status?->value,
            'operating_status' => $this->operating_status?->value,
            'operating_status_label' => $this->operating_status?->label(),
            'status_note' => $this->status_note,
            'reopens_on' => $this->reopens_on?->toDateString(),
            'verification_status' => $this->verification_status?->value,
            'verification_label' => $this->verification_status?->label(),
            'verified_at' => $this->verified_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'pending_changes' => $this->pending_changes,
            'pending_changes_at' => $this->pending_changes_at?->toIso8601String(),
            'photo_url' => $service->link($this->photo_path),
            'manager' => $this->whenLoaded('manager', fn () => $this->manager ? ['id' => $this->manager->id, 'name' => $this->manager->name, 'email' => $this->manager->email] : null),
            'archived' => $this->trashed(),
            'open' => app(CenterHoursService::class)->openNow($this->resource),
            'week' => app(CenterHoursService::class)->week($this->resource),
            'hours' => $this->whenLoaded('hours', fn () => $this->hours->map(fn ($h) => ['weekday' => $h->weekday, 'opens_at' => substr($h->opens_at, 0, 5), 'closes_at' => substr($h->closes_at, 0, 5)])->values()),
            'special_hours' => $this->whenLoaded('specialHours', fn () => $this->specialHours->map(fn ($s) => ['id' => $s->id, 'date' => $s->date->toDateString(), 'is_closed' => $s->is_closed, 'opens_at' => $s->opens_at ? substr($s->opens_at, 0, 5) : null, 'closes_at' => $s->closes_at ? substr($s->closes_at, 0, 5) : null, 'reason' => $s->reason])->values()),
            'materials' => $this->whenLoaded('materials', fn () => $this->materials->map(fn ($m) => [
                'id' => $m->id, 'waste_category_id' => $m->waste_category_id, 'category' => $m->category?->name, 'category_slug' => $m->category?->slug,
                'waste_item_id' => $m->waste_item_id, 'item' => $m->item?->name, 'is_excluded' => $m->is_excluded, 'active' => $m->active,
                'min_kg' => $m->min_kg, 'max_kg' => $m->max_kg, 'daily_limit_kg' => $m->daily_limit_kg, 'condition_note' => $m->condition_note,
                'approval_status' => $m->approval_status?->value, 'approval_label' => $m->approval_status?->label(),
            ])->values()),
            'capacity' => app(CenterCapacityService::class)->usage($this->resource),
            'rating' => app(CenterReviewService::class)->summary($this->resource),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
