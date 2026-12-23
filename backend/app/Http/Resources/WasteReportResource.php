<?php

namespace App\Http\Resources;

use App\Enums\ReportVerificationStatus;
use App\Models\WasteReport;
use App\Models\WasteReportStatusHistory;
use App\Models\WasteReportVerificationHistory;
use App\Services\WasteReportImageService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A waste report. The reporter's view hides staff-only data: internal notes,
 * reassignments, priority history and staff names (shown as "EcoCycle team").
 * forStaff() adds the reporter, assignee and full history.
 *
 * @mixin WasteReport
 */
class WasteReportResource extends JsonResource
{
    private bool $staff = false;

    public function forStaff(): static
    {
        $this->staff = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $userId = $request->user()?->id;
        $isOwner = $userId !== null && $userId === $this->user_id;

        return [
            'id' => $this->id,
            'reference_number' => $this->reference_number,
            'title' => $this->title,
            'description' => $this->description,
            'report_type' => $this->report_type?->value,
            'report_type_label' => $this->report_type?->label(),
            'priority' => $this->priority?->value,
            'priority_label' => $this->priority?->label(),
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            // STEP 09: verification, separate from the operational status above.
            'verification_status' => $this->verification_status?->value,
            'verification_status_label' => $this->verification_status?->label(),
            'rejection_reason' => $this->verification_status === ReportVerificationStatus::Rejected ? $this->rejection_reason : null,
            'evidence_request_reason' => $this->verification_status === ReportVerificationStatus::NeedsMoreEvidence ? $this->evidence_request_reason : null,
            'duplicate_of' => $this->whenLoaded('duplicateOf', fn () => $this->duplicateOf ? ['reference_number' => $this->duplicateOf->reference_number] + ($this->staff ? ['id' => $this->duplicateOf->id] : []) : null),
            'verification_updates' => $this->whenLoaded('verificationHistory', fn () => $this->staff ? null : $this->verificationHistory
                ->filter(fn (WasteReportVerificationHistory $h) => $h->event === 'evidence_submitted'
                    || in_array($h->new_verification_status, [ReportVerificationStatus::NeedsMoreEvidence, ReportVerificationStatus::Rejected, ReportVerificationStatus::Duplicate], true))
                ->map(fn (WasteReportVerificationHistory $h) => [
                    'id' => $h->id,
                    'event' => $h->event,
                    'label' => $h->event === 'evidence_submitted' ? 'You added evidence' : $h->new_verification_status->label(),
                    'message' => $h->decision_reason,
                    'created_at' => $h->created_at?->toIso8601String(),
                ])->values()),
            'category' => $this->whenLoaded('category', fn () => $this->category ? [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'slug' => $this->category->slug,
                'icon' => $this->category->icon,
            ] : null),
            'address' => $this->whenLoaded('address', fn () => $this->address && ($isOwner || $this->staff) ? [
                'id' => $this->address->id,
                'label' => $this->address->label,
                'formatted_address' => $this->address->formatted,
            ] : null),
            'latitude' => $this->latitude === null ? null : (float) $this->latitude,
            'longitude' => $this->longitude === null ? null : (float) $this->longitude,
            'location_description' => $this->location_description,
            'observed_at' => $this->observed_at?->toIso8601String(),
            'is_anonymous_public' => $this->is_anonymous_public,
            'thumbnail_url' => $this->whenLoaded('firstImage', fn () => $this->firstImage ? app(WasteReportImageService::class)->url($this->firstImage) : null),
            'images' => $this->whenLoaded('images', fn () => $this->images->map(fn ($img) => (new WasteReportImageResource($img))->withAnalysis($this->staff)->resolve($request))->values()),
            'image_count' => $this->whenLoaded('images', fn () => $this->images->count()),
            'can' => [
                'edit' => $isOwner && $this->isEditableByReporter(),
                'withdraw' => $isOwner && $this->isEditableByReporter(),
                'add_evidence' => $isOwner && $this->acceptsMoreEvidence(),
            ],
            'status_history' => $this->whenLoaded('statusHistory', fn () => $this->statusHistory
                ->filter(fn (WasteReportStatusHistory $h) => $this->staff || $h->event === 'status')
                ->map(fn (WasteReportStatusHistory $h) => $this->historyEntry($h))
                ->values()),
            'submitted_at' => $this->reported_at?->toIso8601String(),
            'verified_at' => $this->verified_at?->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),

            $this->mergeWhen($this->staff, fn () => [
                'reporter' => $this->whenLoaded('user', fn () => $this->user ? [
                    'id' => $this->user->id,
                    'name' => $this->user->name,
                    'email' => $this->user->email,
                    'phone' => $this->user->phone,
                ] : null),
                'assignee' => $this->whenLoaded('assignee', fn () => $this->assignee ? ['id' => $this->assignee->id, 'name' => $this->assignee->name] : null),
                'assigned_at' => $this->assigned_at?->toIso8601String(),
                'ai_suggestion' => $this->whenLoaded('images', fn () => $this->aiSuggestion()),
                'next_statuses' => array_map(fn ($s) => ['value' => $s->value, 'label' => $s->label(), 'needs_reason' => $this->status->needsReasonFor($s)], $this->status->nextStatuses()),
                'priority_history' => $this->whenLoaded('priorityHistory', fn () => $this->priorityHistory->map(fn ($h) => [
                    'id' => $h->id,
                    'old_priority' => $h->old_priority?->value,
                    'new_priority' => $h->new_priority?->value,
                    'reason' => $h->reason,
                    'changed_by' => $h->changedBy ? ['id' => $h->changedBy->id, 'name' => $h->changedBy->name] : null,
                    'created_at' => $h->created_at?->toIso8601String(),
                ])->values()),
            ]),
        ];
    }

    /**
     * One suggestion for the whole report from its analysed photos: the most
     * confident classification, every detected item counted, and a hazard flag.
     *
     * @return array<string, mixed>|null
     */
    private function aiSuggestion(): ?array
    {
        $analyses = $this->images->map(fn ($img) => $img->relationLoaded('analysis') ? $img->analysis : null)->filter();
        if ($analyses->isEmpty()) {
            return null;
        }

        $done = $analyses->where('status', 'completed');
        $best = $done->sortByDesc('confidence')->first();
        $items = $done->flatMap(fn ($a) => $a->detections ?? [])->groupBy('item')
            ->map(fn ($group, $item) => ['item' => $item, 'category' => $group->first()['category'], 'count' => $group->count(), 'max_confidence' => $group->max('confidence')])
            ->sortByDesc('count')->values();

        return [
            'status' => $done->isNotEmpty() ? 'completed' : ($analyses->contains('status', 'pending') ? 'pending' : 'failed'),
            'analysed_photos' => $done->count(),
            'total_photos' => $this->images->count(),
            'category' => $best?->predicted_category,
            'confidence' => $best?->confidence,
            'matches_reporter' => $best && $this->category ? $best->predicted_category === $this->category->slug : null,
            'items' => $items,
            'possibly_hazardous' => $items->contains(fn ($i) => $i['category'] === 'hazardous') || $best?->predicted_category === 'hazardous',
        ];
    }

    /** @return array<string, mixed> */
    private function historyEntry(WasteReportStatusHistory $h): array
    {
        $entry = [
            'id' => $h->id,
            'event' => $h->event,
            'old_status' => $h->old_status?->value,
            'new_status' => $h->new_status?->value,
            'new_status_label' => $h->new_status?->label(),
            'reason' => $h->change_reason,
            'created_at' => $h->created_at?->toIso8601String(),
        ];

        if ($this->staff) {
            return $entry + [
                'internal_note' => $h->internal_note,
                'changed_by' => $h->changedBy ? ['id' => $h->changedBy->id, 'name' => $h->changedBy->name] : null,
            ];
        }

        return $entry + ['changed_by_label' => $h->changed_by === $this->user_id ? 'You' : 'EcoCycle team'];
    }
}
