<?php

namespace App\Http\Resources;

use App\Models\VehicleDocument;
use App\Services\VehicleDocumentService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin VehicleDocument */
class VehicleDocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $state = $this->archived_at || $this->renewed_by_id ? null : app(VehicleDocumentService::class)->stateOf($this->resource);

        return [
            'id' => $this->id,
            'vehicle_id' => $this->vehicle_id,
            'type' => $this->type?->value,
            'type_label' => $this->type?->label(),
            'document_number' => $this->document_number,
            'issuer' => $this->issuer,
            'starts_on' => $this->starts_on?->toDateString(),
            'expires_on' => $this->expires_on?->toDateString(),
            'cost' => (float) $this->cost,
            'has_file' => (bool) $this->file_path,
            'file_name' => $this->file_name,
            'state' => $state?->value ?? ($this->renewed_by_id ? 'renewed' : 'archived'),
            'state_label' => $state?->label() ?? ($this->renewed_by_id ? 'Renewed' : 'Archived'),
            'renewed_by_id' => $this->renewed_by_id,
            'archived_at' => $this->archived_at?->toIso8601String(),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
