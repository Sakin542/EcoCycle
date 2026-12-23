<?php

namespace App\Http\Resources;

use App\Enums\PermissionSlug;
use App\Models\CleanupAssignment;
use App\Models\WasteReport;
use App\Models\WasteReportVerificationHistory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A waste report as the verification screens see it (STEP 09): the staff view of the
 * report plus who verified it, the evidence assessment, the full verification history
 * (with internal notes) and its cleanup jobs.
 *
 * Reporter contact details (email, phone) are shown only to staff who may view users;
 * everyone else on the verification team sees the name alone.
 *
 * @mixin WasteReport
 */
class WasteReportVerificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $base = (new WasteReportResource($this->resource))->forStaff()->resolve($request);
        if (isset($base['reporter']) && ! $request->user()?->hasPermission(PermissionSlug::UsersView)) {
            $base['reporter'] = array_intersect_key($base['reporter'], array_flip(['id', 'name']));
        }

        $open = $this->verification_status?->isOpen() ?? false;

        return $base + [
            'district' => $this->whenLoaded('address', fn () => $this->address?->district),
            'verified_by' => $this->whenLoaded('verifier', fn () => $this->verifier ? ['id' => $this->verifier->id, 'name' => $this->verifier->name] : null),
            'verification_notes' => $this->verification_notes,
            'stored_rejection_reason' => $this->rejection_reason,
            'evidence' => [
                'status' => $this->evidence_status?->value,
                'label' => $this->evidence_status?->label(),
                'reviewed_by' => $this->whenLoaded('evidenceReviewer', fn () => $this->evidenceReviewer ? ['id' => $this->evidenceReviewer->id, 'name' => $this->evidenceReviewer->name] : null),
                'reviewed_at' => $this->evidence_reviewed_at?->toIso8601String(),
            ],
            'verification_history' => $this->whenLoaded('verificationHistory', fn () => $this->verificationHistory->map(fn (WasteReportVerificationHistory $h) => [
                'id' => $h->id,
                'event' => $h->event,
                'old_status' => $h->old_verification_status?->value,
                'new_status' => $h->new_verification_status?->value,
                'new_status_label' => $h->new_verification_status?->label(),
                'decision_reason' => $h->decision_reason,
                'internal_notes' => $h->internal_notes,
                'admin' => $h->admin ? ['id' => $h->admin->id, 'name' => $h->admin->name] : null,
                'by_reporter' => $h->admin_id === null,
                'created_at' => $h->created_at?->toIso8601String(),
            ])->values()),
            'cleanup_assignments' => $this->whenLoaded('cleanupAssignments', fn () => $this->cleanupAssignments->map(fn (CleanupAssignment $a) => [
                'id' => $a->id,
                'status' => $a->status->value,
                'status_label' => $a->status->label(),
                'collector' => $a->collector ? ['id' => $a->collector->id, 'name' => $a->collector->name] : null,
                'vehicle' => $a->vehicle?->vehicle_code,
                'scheduled_at' => $a->scheduled_at?->toIso8601String(),
                'completed_at' => $a->completed_at?->toIso8601String(),
                'completion_review' => $a->latestCompletionReview ? ['status' => $a->latestCompletionReview->status->value, 'label' => $a->latestCompletionReview->status->label()] : null,
            ])->values()),
            'verification_actions' => [
                'start_review' => $this->verification_status?->value === 'pending',
                'approve' => $open,
                'reject' => $open,
                'request_evidence' => $open && $this->verification_status?->value !== 'needs_more_evidence',
                'review_evidence' => $open,
                // Approved and not yet handed to a cleanup job (a cancelled job returns the report to Verified).
                'assign_cleanup' => $this->verification_status?->value === 'approved' && $this->status?->value === 'verified',
                'is_own_report' => $request->user()?->id === $this->user_id,
            ],
        ];
    }
}
