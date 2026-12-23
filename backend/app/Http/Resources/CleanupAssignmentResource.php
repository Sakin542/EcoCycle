<?php

namespace App\Http\Resources;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\CleanupEvidenceType;
use App\Enums\CompletionReviewStatus;
use App\Enums\PermissionSlug;
use App\Models\CleanupAssignment;
use App\Models\CleanupCompletionReview;
use App\Services\WasteReportImageService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A cleanup job (STEP 09). The report summary carries what the collector needs to find
 * and judge the site (location, type, category, description, photos) but never the
 * reporter's identity. `can` lists what the requesting user may do next.
 *
 * @mixin CleanupAssignment
 */
class CleanupAssignmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $staff = (bool) $user?->hasPermission(PermissionSlug::CleanupsManage);
        $mine = $user !== null && $this->isAssignedTo($user) && $this->status->isActive();
        $review = $this->relationLoaded('latestCompletionReview') ? $this->latestCompletionReview : null;
        $awaitingReview = $this->status === CleanupAssignmentStatus::Completed && $review?->status === CompletionReviewStatus::AwaitingReview;
        $images = app(WasteReportImageService::class);

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'priority' => $this->priority?->value,
            'priority_label' => $this->priority?->label(),
            'instructions' => $this->instructions,
            'assigned_at' => $this->assigned_at?->toIso8601String(),
            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'completion_notes' => $this->completion_notes,
            'reassigned_from_id' => $this->reassigned_from_id,
            'created_at' => $this->created_at?->toIso8601String(),

            'report' => $this->whenLoaded('report', fn () => $this->report ? [
                'id' => $this->report->id,
                'reference_number' => $this->report->reference_number,
                'title' => $this->report->title,
                'description' => $this->report->description,
                'report_type' => $this->report->report_type?->value,
                'report_type_label' => $this->report->report_type?->label(),
                'priority' => $this->report->priority?->value,
                'status' => $this->report->status?->value,
                'status_label' => $this->report->status?->label(),
                'category' => $this->report->relationLoaded('category') && $this->report->category ? ['id' => $this->report->category->id, 'name' => $this->report->category->name] : null,
                'latitude' => $this->report->latitude === null ? null : (float) $this->report->latitude,
                'longitude' => $this->report->longitude === null ? null : (float) $this->report->longitude,
                'location_description' => $this->report->location_description,
                'address' => $this->report->relationLoaded('address') && $this->report->address ? $this->report->address->formatted : null,
                'thumbnail_url' => $this->report->relationLoaded('firstImage') && $this->report->firstImage ? $images->url($this->report->firstImage) : null,
                'images' => $this->report->relationLoaded('images') ? $this->report->images->map(fn ($img) => ['id' => $img->id, 'url' => $images->url($img)])->values() : null,
            ] : null),
            'collector' => $this->whenLoaded('collector', fn () => $this->collector ? ['id' => $this->collector->id, 'name' => $this->collector->name] + ($staff ? ['phone' => $this->collector->phone] : []) : null),
            'vehicle' => $this->whenLoaded('vehicle', fn () => $this->vehicle ? [
                'id' => $this->vehicle->id,
                'vehicle_code' => $this->vehicle->vehicle_code,
                'registration_number' => $this->vehicle->registration_number,
                'vehicle_type' => $this->vehicle->vehicle_type?->value,
            ] : null),
            'assigned_by' => $this->whenLoaded('assigner', fn () => $this->assigner ? ['id' => $this->assigner->id, 'name' => $this->assigner->name] : null),
            'reassigned_from' => $this->whenLoaded('reassignedFrom', fn () => $this->reassignedFrom ? [
                'id' => $this->reassignedFrom->id,
                'collector' => $this->reassignedFrom->collector?->name,
            ] : null),
            'before_count' => $this->before_evidences_count ?? null,
            'after_count' => $this->after_evidences_count ?? null,
            'evidence' => $this->whenLoaded('evidences', fn () => [
                'before' => CleanupEvidenceResource::collection($this->evidences->where('image_type', CleanupEvidenceType::Before)->values())->resolve($request),
                'after' => CleanupEvidenceResource::collection($this->evidences->where('image_type', CleanupEvidenceType::After)->values())->resolve($request),
            ]),
            'completion_review' => $review ? $this->review($review) : null,
            'completion_reviews' => $this->whenLoaded('completionReviews', fn () => $this->completionReviews->map(fn ($r) => $this->review($r))->values()),
            'can' => [
                'start' => $mine && in_array($this->status, [CleanupAssignmentStatus::Assigned, CleanupAssignmentStatus::Scheduled], true),
                'upload_before' => ($mine || $staff) && in_array($this->status, [CleanupAssignmentStatus::Assigned, CleanupAssignmentStatus::Scheduled, CleanupAssignmentStatus::InProgress], true),
                'upload_after' => ($mine || $staff) && $this->status === CleanupAssignmentStatus::InProgress,
                'submit_completion' => $mine && $this->status === CleanupAssignmentStatus::InProgress,
                'schedule' => $staff && in_array($this->status, [CleanupAssignmentStatus::Assigned, CleanupAssignmentStatus::Scheduled], true),
                'assign' => $staff && ($this->status === CleanupAssignmentStatus::PendingAssignment || $this->status->canMoveTo(CleanupAssignmentStatus::Reassigned)),
                'cancel' => $staff && $this->status->canMoveTo(CleanupAssignmentStatus::Cancelled),
                'review_completion' => $staff && $awaitingReview && $this->collector_id !== $user?->id,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function review(CleanupCompletionReview $review): array
    {
        return [
            'id' => $review->id,
            'status' => $review->status->value,
            'status_label' => $review->status->label(),
            'submission_notes' => $review->submission_notes,
            'submitted_at' => $review->submitted_at?->toIso8601String(),
            'submitted_by' => $review->relationLoaded('submitter') && $review->submitter ? $review->submitter->name : null,
            'review_notes' => $review->review_notes,
            'reviewed_at' => $review->reviewed_at?->toIso8601String(),
            'reviewed_by' => $review->relationLoaded('reviewer') && $review->reviewer ? $review->reviewer->name : null,
        ];
    }
}
