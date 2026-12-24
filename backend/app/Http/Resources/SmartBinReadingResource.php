<?php

namespace App\Http\Resources;

use App\Enums\BinCondition;
use App\Models\SmartBinReading;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SmartBinReading */
class SmartBinReadingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'fill_percentage' => $this->fill_percentage,
            'condition' => BinCondition::fromLevel($this->fill_percentage)->value,
            'source' => $this->source?->value,
            'note' => $this->note,
            'recorded_at' => $this->recorded_at?->toIso8601String(),
            // whenLoaded() would give null for readings with no recorder; those were entered by the system.
            'recorded_by' => $this->relationLoaded('recorder') ? ($this->recorder?->name ?? 'System') : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
