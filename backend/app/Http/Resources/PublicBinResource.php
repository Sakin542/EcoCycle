<?php

namespace App\Http\Resources;

use App\Models\SmartBin;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A bin as residents see it (STEP 15): code, name, type, waste category, location and a simple
 * condition. No fill level, history, costs, serial numbers or staff names.
 *
 * @mixin SmartBin
 */
class PublicBinResource extends JsonResource
{
    private ?int $distance = null;

    public function withDistance(?int $meters): static
    {
        $this->distance = $meters;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $condition = $this->resource->condition();

        return [
            'id' => $this->id,
            'bin_code' => $this->bin_code,
            'name' => $this->name,
            'bin_type' => $this->bin_type?->value,
            'bin_type_label' => $this->bin_type?->label(),
            'category' => $this->whenLoaded('category', fn () => $this->category ? ['id' => $this->category->id, 'name' => $this->category->name] : null),
            'latitude' => (float) $this->latitude,
            'longitude' => (float) $this->longitude,
            'area' => $this->area,
            'location_text' => $this->resource->locationText(),
            'condition' => $condition->value,
            'condition_label' => $condition->label(),
            'distance_m' => $this->distance,
        ];
    }
}
