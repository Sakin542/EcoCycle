<?php

namespace App\Http\Resources;

use App\Models\SmartBinEstimateCheck;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** An estimate against the next real reading (STEP 15). @mixin SmartBinEstimateCheck */
class BinEstimateCheckResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'bin' => $this->whenLoaded('smartBin', fn () => $this->smartBin ? ['id' => $this->smartBin->id, 'bin_code' => $this->smartBin->bin_code, 'name' => $this->smartBin->name] : null),
            'estimated_level' => $this->estimated_level,
            'actual_level' => $this->actual_level,
            'error' => $this->error,
            'hours_ahead' => $this->hours_ahead,
            'confidence' => $this->confidence?->value,
            'method' => $this->method,
            'reading_at' => $this->whenLoaded('reading', fn () => $this->reading?->recorded_at?->toIso8601String()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
