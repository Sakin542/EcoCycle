<?php

namespace App\Http\Resources;

use App\Enums\ProcessingStatus;
use App\Enums\SubmissionStatus;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Services\Recycling\GradeSuggestionService;
use App\Services\Recycling\PhotoCheckService;
use App\Services\Recycling\RecyclingSubmissionService;
use App\Services\WasteBank\DepositService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A recycling submission (STEP 18). Two views:
 * - resident (default): their own data, the center's grades and weights, a friendly photo tip;
 *   NEVER an AI grade, a confidence or model details;
 * - staff (->forStaff()): the resident's first name, the photo check and the AI suggestion state.
 *
 * @mixin RecyclingSubmission
 */
class RecyclingSubmissionResource extends JsonResource
{
    private bool $staff = false;

    private bool $detail = false;

    public function forStaff(): static
    {
        $this->staff = true;

        return $this;
    }

    public function detail(): static
    {
        $this->detail = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $s = $this->resource;
        $items = $s->relationLoaded('items') ? $s->items : collect();
        $kg = fn ($v) => $v === null ? null : round((float) $v, 2);
        $recycled = $items->sum(fn ($i) => $i->relationLoaded('recyclingTransaction') && $i->recyclingTransaction?->processing_status === ProcessingStatus::Completed ? (float) $i->recyclingTransaction->recycled_weight : 0);
        $inProcess = $items->sum(fn ($i) => $i->relationLoaded('recyclingTransaction') && $i->recyclingTransaction && ! $i->recyclingTransaction->processing_status->isFinal() ? (float) $i->accepted_weight_kg : 0);

        return [
            'id' => $s->id,
            'submission_code' => $s->submission_code,
            'method' => $s->method?->value,
            'method_label' => $s->method?->label(),
            'status' => $s->status?->value,
            'status_label' => $s->status?->label(),
            'status_icon' => $s->status?->icon(),
            'stage' => $this->stage($s, $items),
            'editable' => $s->status?->editable() ?? false,
            'cancellable' => $s->status?->cancellable() ?? false,
            'planned_date' => $s->planned_date?->toDateString(),
            'time_slot' => $s->relationLoaded('timeSlot') && $s->timeSlot ? ['id' => $s->timeSlot->id, 'name' => $s->timeSlot->name, 'start_time' => substr((string) $s->timeSlot->start_time, 0, 5), 'end_time' => substr((string) $s->timeSlot->end_time, 0, 5)] : null,
            'center' => $s->relationLoaded('center') && $s->center ? ['id' => $s->center->id, 'name' => $s->center->name, 'center_code' => $s->center->center_code, 'location_text' => $s->center->locationText(), 'phone' => $s->center->phone] : null,
            'address' => ! $this->staff && $s->relationLoaded('address') && $s->address ? ['id' => $s->address->id, 'label' => $s->address->display_label, 'text' => $s->address->formatted] : null,
            'resident' => $this->staff && $s->relationLoaded('user') && $s->user ? ['first_name' => strtok((string) $s->user->name, ' ') ?: 'Resident'] : null,
            'pickup' => $s->relationLoaded('collectionRequest') && $s->collectionRequest ? ['id' => $s->collectionRequest->id, 'request_code' => $s->collectionRequest->request_code, 'status' => $s->collectionRequest->status?->value, 'status_label' => $s->collectionRequest->status?->label()] : null,
            'notes' => $s->notes,
            'reason' => $s->reason,
            'totals' => [
                'materials' => $items->count(),
                'estimated_kg' => $kg($items->filter(fn ($i) => $i->estimated_unit?->value === 'kg')->sum(fn ($i) => (float) $i->estimated_quantity)),
                'received_kg' => $kg($items->sum(fn ($i) => (float) $i->received_weight_kg)),
                'accepted_kg' => $kg($items->sum(fn ($i) => (float) $i->accepted_weight_kg)),
                'rejected_kg' => $kg($items->sum(fn ($i) => (float) $i->rejected_weight_kg)),
                'recycled_kg' => $kg($recycled),
                'in_process_kg' => $kg($inProcess),
            ],
            'items' => $items->map(fn (RecyclingSubmissionItem $i) => $this->item($i))->values(),
            'history' => $this->when($this->detail && $s->relationLoaded('histories'), fn () => $s->histories->map(fn ($h) => [
                'old_status' => $h->old_status?->value, 'new_status' => $h->new_status?->value, 'label' => $h->new_status?->label(), 'icon' => $h->new_status?->icon(),
                'note' => $h->note, 'by' => $this->staff && $h->relationLoaded('changer') ? $h->changer?->name : null, 'at' => $h->created_at?->toIso8601String(),
            ])->values()),
            'submitted_at' => $s->submitted_at?->toIso8601String(),
            'accepted_at' => $s->accepted_at?->toIso8601String(),
            'received_at' => $s->received_at?->toIso8601String(),
            'completed_at' => $s->completed_at?->toIso8601String(),
            // STEP 19: the waste bank deposit this submission earned (detail pages only).
            'deposit' => $this->when($this->detail && $s->status === SubmissionStatus::Completed, function () use ($s) {
                $d = app(DepositService::class)->ready() ? $s->deposit()->first() : null;

                return $d ? ['id' => $d->id, 'deposit_code' => $d->deposit_code, 'status' => $d->status?->value, 'status_label' => $d->status?->label(), 'total_value' => (string) $d->total_value, 'points' => (int) $d->points] : null;
            }),
            'created_at' => $s->created_at?->toIso8601String(),
            'suggestion_after_choice' => $this->when($this->staff, fn () => (bool) config('ecocycle.recycling.suggestion_after_choice')),
        ];
    }

    /** @return array<string, mixed> */
    private function item(RecyclingSubmissionItem $i): array
    {
        $photos = $i->relationLoaded('photos') ? $i->photos : collect();
        $tx = $i->relationLoaded('recyclingTransaction') ? $i->recyclingTransaction : null;
        $links = app(RecyclingSubmissionService::class);
        $checks = app(PhotoCheckService::class);
        $kg = fn ($v) => $v === null ? null : round((float) $v, 2);

        $row = [
            'id' => $i->id,
            'category' => $i->relationLoaded('category') && $i->category ? ['id' => $i->category->id, 'name' => $i->category->name, 'slug' => $i->category->slug] : null,
            'item' => $i->relationLoaded('item') && $i->item ? ['id' => $i->item->id, 'name' => $i->item->name] : null,
            'estimated_quantity' => $kg($i->estimated_quantity),
            'estimated_unit' => $i->estimated_unit?->value,
            'original' => $i->original_waste_category_id ? [
                'category' => $i->relationLoaded('originalCategory') ? $i->originalCategory?->name : null,
                'item' => $i->relationLoaded('originalItem') ? $i->originalItem?->name : null,
            ] : null,
            'added_by_center' => $i->added_by_center,
            'received_weight_kg' => $kg($i->received_weight_kg),
            'accepted_weight_kg' => $kg($i->accepted_weight_kg),
            'rejected_weight_kg' => $kg($i->rejected_weight_kg),
            'grade' => $i->grade?->value,
            'grade_label' => $i->grade?->short(),
            'grade_icon' => $i->grade?->icon(),
            'grade_reason' => $i->grade_reason?->value,
            'grade_reason_label' => $i->grade_reason?->label(),
            'grade_reason_text' => $i->grade_reason_text,
            'note' => $i->note,
            'processing' => $tx ? [
                'status' => $tx->processing_status?->value,
                'label' => match (true) {
                    $tx->processing_status === ProcessingStatus::Completed => 'Recycled',
                    $tx->processing_status === ProcessingStatus::Rejected => 'Rejected',
                    default => 'In process',
                },
                'recycled_kg' => $tx->processing_status === ProcessingStatus::Completed ? $kg($tx->recycled_weight) : null,
            ] : null,
            'photos' => $photos->map(fn ($p) => array_merge(
                ['id' => $p->id, 'taken_by' => $p->taken_by, 'url' => $links->link($p->path)],
                $this->staff
                    ? ['check' => $p->relationLoaded('analysis') && $p->analysis ? [
                        'status' => $p->analysis->status, 'result' => $p->analysis->check_result?->value, 'message' => $p->analysis->check_message,
                        'predicted_category' => $p->analysis->predicted_category, 'confidence' => $p->analysis->confidence,
                    ] : null]
                    : ['tip' => $p->relationLoaded('analysis') && $p->analysis?->status === 'completed' ? $checks->residentTip($p->analysis->check_result) : null],
            ))->values(),
        ];
        // AI details are for center staff and admins only (residents get neither key).
        if ($this->staff) {
            $row['suggestion'] = app(GradeSuggestionService::class)->state($i);
            $row['ai_record'] = $i->ai_suggestion_shown ? ['suggested' => $i->ai_suggested_grade, 'agreed' => $i->ai_agreed] : null;
        }

        return $row;
    }

    /** Resident-facing stage: submitted, accepted, received, being processed, recycled. */
    private function stage(RecyclingSubmission $s, $items): string
    {
        if ($s->status !== SubmissionStatus::Completed) {
            return $s->status?->value ?? 'draft';
        }
        $txs = $items->map(fn ($i) => $i->relationLoaded('recyclingTransaction') ? $i->recyclingTransaction : null)->filter();

        return $txs->isNotEmpty() && $txs->every(fn ($t) => $t->processing_status->isFinal()) ? 'recycled' : 'being_processed';
    }
}
