<?php

namespace App\Http\Resources;

use App\Enums\Biodegradability;
use App\Enums\CatalogStatus;
use App\Enums\Recyclability;
use App\Models\WasteCategory;
use App\Services\PublicImageStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WasteCategory */
class WasteCategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $images = app(PublicImageStorage::class);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'icon' => $this->icon,
            'image_url' => $images->url($this->image_path),
            'unit' => $this->unit?->value,
            'recyclable' => $this->recyclable?->value,
            'recyclable_label' => $this->recyclable?->label(),
            'biodegradable' => $this->biodegradable?->value,
            'biodegradable_label' => $this->biodegradable?->label(),
            'recycling_info' => $this->recycling_info,
            'disposal_guidance' => $this->disposal_guidance,
            'safety_notice' => $this->safety_notice,
            'points_per_unit' => (float) $this->points_per_unit,
            'status' => $this->status?->value,
            'sort_order' => $this->sort_order,
            'items_count' => $this->whenCounted('items_count'),
            'active_items_count' => $this->whenCounted('active_items_count'),
            'archived_at' => $this->deleted_at?->toIso8601String(),
            // Kept for clients written before STEP 07 (derived, read-only).
            'is_recyclable' => $this->recyclable !== null && $this->recyclable !== Recyclability::No,
            'is_biodegradable' => $this->biodegradable === Biodegradability::Yes,
            'is_active' => $this->status === CatalogStatus::Active && $this->deleted_at === null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
