<?php

namespace App\Http\Resources;

use App\Models\SmartBinOverflowEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SmartBinOverflowEvent */
class SmartBinOverflowEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cause' => $this->cause?->value,
            'highest_level' => $this->highest_level,
            'started_at' => $this->started_at?->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'open' => $this->resolved_at === null,
            'reported_by' => $this->whenLoaded('reporter', fn () => $this->reporter?->name),
            'resolved_by' => $this->whenLoaded('resolver', fn () => $this->resolver?->name),
            'note' => $this->note,
        ];
    }
}
