<?php

namespace App\Http\Resources;

use App\Enums\CatalogStatus;
use App\Models\WasteItem;
use App\Services\PublicImageStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WasteItem */
class WasteItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'waste_category_id' => $this->waste_category_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'image_url' => app(PublicImageStorage::class)->url($this->image_path),
            'unit' => $this->unit?->value,
            // Guide price in BDT per unit; null when there is no buying price.
            'estimated_price' => $this->estimated_price === null ? null : (float) $this->estimated_price,
            'is_recyclable' => $this->is_recyclable,
            'status' => $this->status?->value,
            'is_active' => $this->status === CatalogStatus::Active && $this->deleted_at === null,
            'archived_at' => $this->deleted_at?->toIso8601String(),
            'category' => $this->whenLoaded('category', fn () => $this->category ? [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'slug' => $this->category->slug,
                'icon' => $this->category->icon,
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
