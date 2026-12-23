<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\CompletionReviewStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cleanup\ReviewCleanupCompletionRequest;
use App\Http\Resources\CleanupAssignmentResource;
use App\Http\Responses\ApiResponse;
use App\Models\CleanupAssignment;
use App\Services\CleanupAssignmentService;
use Illuminate\Http\JsonResponse;

/** PATCH /admin/cleanup-assignments/{id}/review-completion (STEP 09); requires cleanups.manage. */
class CleanupCompletionController extends Controller
{
    public function __construct(private readonly CleanupAssignmentService $cleanups) {}

    public function review(ReviewCleanupCompletionRequest $request, CleanupAssignment $cleanupAssignment): JsonResponse
    {
        $decision = match ($request->validated('decision')) {
            'approve' => CompletionReviewStatus::CompletionApproved,
            'reject' => CompletionReviewStatus::CompletionRejected,
            default => CompletionReviewStatus::AdditionalEvidenceRequired,
        };
        $assignment = $this->cleanups->reviewCompletion($cleanupAssignment, $request->user(), $decision, $request->validated('review_notes'));

        return ApiResponse::success(new CleanupAssignmentResource($assignment), $decision->label());
    }
}
