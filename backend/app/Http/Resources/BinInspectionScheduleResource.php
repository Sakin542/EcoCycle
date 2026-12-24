<?php

namespace App\Http\Resources;

use App\Models\SmartBinInspectionSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SmartBinInspectionSchedule */
class BinInspectionScheduleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'smart_bin_id' => $this->smart_bin_id,
            'every_days' => $this->every_days,
            'next_due_on' => $this->next_due_on?->toDateString(),
            'active' => $this->active,
            'collector' => $this->whenLoaded('collector', fn () => $this->collector ? ['id' => $this->collector->id, 'name' => $this->collector->relationLoaded('user') ? $this->collector->user?->name : null] : null),
            'bin' => $this->whenLoaded('smartBin', fn () => $this->smartBin ? ['id' => $this->smartBin->id, 'bin_code' => $this->smartBin->bin_code, 'name' => $this->smartBin->name, 'area' => $this->smartBin->area] : null),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
