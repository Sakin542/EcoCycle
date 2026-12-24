<?php

namespace App\Http\Resources;

use App\Models\RecyclingCenter;
use App\Services\RecyclingCenters\CenterHoursService;
use App\Services\RecyclingCenters\CenterMaterialService;
use App\Services\RecyclingCenterService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A center as residents see it (STEP 17): public fields only. No license or its file, no
 * internal notes, no capacity in kg, no supplier details, no manager.
 *
 * @mixin RecyclingCenter
 */
class PublicRecyclingCenterResource extends JsonResource
{
    private ?int $distance = null;

    private ?array $open = null;

    private ?array $rating = null;

    private bool $detail = false;

    /** @param array<string, mixed>|null $open @param array<string, mixed>|null $rating */
    public function withExtras(?int $distance, ?array $open, ?array $rating): static
    {
        [$this->distance, $this->open, $this->rating] = [$distance, $open, $rating];

        return $this;
    }

    public function detail(): static
    {
        $this->detail = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $open = $this->open ?? app(CenterHoursService::class)->openNow($this->resource);
        $located = $this->latitude !== null && $this->longitude !== null;

        return [
            'id' => $this->id,
            'center_code' => $this->center_code,
            'name' => $this->name,
            'description' => $this->description,
            'division' => $this->division,
            'district' => $this->district,
            'upazila' => $this->upazila,
            'area' => $this->area,
            'street_address' => $this->street_address,
            'location_text' => $this->resource->locationText(),
            'latitude' => $located ? (float) $this->latitude : null,
            'longitude' => $located ? (float) $this->longitude : null,
            'navigate_url' => $located ? "https://www.google.com/maps/dir/?api=1&destination={$this->latitude},{$this->longitude}" : null,
            'phone' => $this->phone,
            'email' => $this->email,
            'website' => $this->website,
            'operating_status' => $this->operating_status?->value,
            'operating_status_label' => $this->operating_status?->label(),
            'status_note' => $this->operating_status?->value !== 'open' ? $this->status_note : null,
            'reopens_on' => $this->reopens_on?->toDateString(),
            'open' => $open,
            'rating' => $this->rating,
            'distance_m' => $this->distance,
            'photo_url' => app(RecyclingCenterService::class)->link($this->photo_path),
            'materials' => $this->whenLoaded('materials', fn () => app(CenterMaterialService::class)->accepted($this->resource)),
            $this->mergeWhen($this->detail, fn () => [
                'week' => app(CenterHoursService::class)->week($this->resource),
                'special_hours' => $this->resource->specialHours()->whereDate('date', '>=', now(config('ecocycle.recycling_centers.timezone'))->toDateString())->limit(20)->get()
                    ->map(fn ($s) => ['date' => $s->date->toDateString(), 'is_closed' => $s->is_closed, 'opens_at' => $s->opens_at ? substr($s->opens_at, 0, 5) : null, 'closes_at' => $s->closes_at ? substr($s->closes_at, 0, 5) : null, 'reason' => $s->reason])->all(),
            ]),
        ];
    }
}
