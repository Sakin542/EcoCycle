<?php

namespace App\Http\Resources;

use App\Models\RecyclingTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A processing record (STEP 17), with its allowed next steps and history. @mixin RecyclingTransaction */
class RecyclingRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $tz = config('ecocycle.recycling_centers.timezone');

        return [
            'id' => $this->id,
            'recycling_center_id' => $this->recycling_center_id,
            'center' => $this->whenLoaded('recyclingCenter', fn () => $this->recyclingCenter ? ['id' => $this->recyclingCenter->id, 'center_code' => $this->recyclingCenter->center_code, 'name' => $this->recyclingCenter->name] : null),
            'source' => $this->source?->value,
            'source_label' => $this->source?->label(),
            'supplier_note' => $this->supplier_note,
            'collection' => $this->whenLoaded('collection', fn () => $this->collection ? [
                'id' => $this->collection->id,
                'request_code' => $this->collection->relationLoaded('collectionRequest') ? $this->collection->collectionRequest?->request_code : null,
                'actual_weight' => $this->collection->actual_weight !== null ? (float) $this->collection->actual_weight : null,
            ] : null),
            'category' => $this->whenLoaded('category', fn () => $this->category ? ['id' => $this->category->id, 'name' => $this->category->name] : null),
            'received_weight' => (float) $this->received_weight,
            'recycled_weight' => (float) $this->recycled_weight,
            'rejected_weight' => (float) $this->rejected_weight,
            'recovery_rate' => $this->processing_status?->isFinal() ? $this->resource->recoveryRate() : null,
            'status' => $this->processing_status?->value,
            'status_label' => $this->processing_status?->label(),
            'next_steps' => array_map(fn ($s) => $s->value, $this->processing_status?->nextSteps() ?? []),
            'final' => $this->processing_status?->isFinal(),
            'received_at' => $this->transaction_date?->copy()->setTimezone($tz)->toIso8601String(),
            'received_by' => $this->whenLoaded('receiver', fn () => $this->receiver?->name),
            'notes' => $this->notes,
            'loss_note' => $this->loss_note,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'corrected_at' => $this->corrected_at?->toIso8601String(),
            'correction_reason' => $this->correction_reason,
            'history' => $this->whenLoaded('logs', fn () => $this->logs->map(fn ($l) => [
                'old_status' => $l->old_status?->value, 'new_status' => $l->new_status?->value, 'recycled_weight' => $l->recycled_weight,
                'rejected_weight' => $l->rejected_weight, 'note' => $l->note, 'by' => $l->relationLoaded('changer') ? $l->changer?->name : null,
                'at' => $l->created_at?->toIso8601String(),
            ])->values()),
        ];
    }
}
