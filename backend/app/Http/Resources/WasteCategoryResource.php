<?php

namespace App\Http\Resources;

use App\Models\WasteCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WasteCategory */
class WasteCategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'icon' => $this->icon,
            'unit' => $this->unit?->value,
            'is_recyclable' => $this->is_recyclable,
            'is_biodegradable' => $this->is_biodegradable,
            'points_per_unit' => (float) $this->points_per_unit,
            'is_active' => $this->is_active,
            'sort_order' => $this->sort_order,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
