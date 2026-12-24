<?php

namespace App\Http\Resources;

use App\Models\SmartBinProblemReport;
use App\Services\SmartBins\SmartBinProblemService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SmartBinProblemReport */
class SmartBinProblemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'smart_bin_id' => $this->smart_bin_id,
            'bin' => $this->whenLoaded('smartBin', fn () => $this->smartBin ? ['id' => $this->smartBin->id, 'bin_code' => $this->smartBin->bin_code, 'name' => $this->smartBin->name] : null),
            'type' => $this->type?->value,
            'type_label' => $this->type?->label(),
            'description' => $this->description,
            'photo_url' => app(SmartBinProblemService::class)->photoUrl($this->resource),
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'reported_by' => $this->whenLoaded('reporter', fn () => $this->reporter?->name),
            'resolved_by' => $this->whenLoaded('resolver', fn () => $this->resolver?->name),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'resolution_note' => $this->resolution_note,
            'maintenance' => $this->whenLoaded('maintenance', fn () => $this->maintenance ? ['id' => $this->maintenance->id, 'status' => $this->maintenance->status?->value] : null),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
