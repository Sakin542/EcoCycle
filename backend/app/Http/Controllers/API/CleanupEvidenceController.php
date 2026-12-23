<?php

namespace App\Http\Controllers\API;

use App\Enums\CleanupEvidenceType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cleanup\StoreCleanupEvidenceRequest;
use App\Http\Resources\CleanupEvidenceResource;
use App\Http\Responses\ApiResponse;
use App\Models\CleanupAssignment;
use App\Policies\CleanupAssignmentPolicy;
use App\Services\CleanupEvidenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** /cleanup-assignments/{id}/evidence: before and after photos (STEP 09). */
class CleanupEvidenceController extends Controller
{
    public function __construct(private readonly CleanupEvidenceService $evidence) {}

    public function index(Request $request, CleanupAssignment $cleanupAssignment): JsonResponse
    {
        Gate::authorize('view', $cleanupAssignment);

        $photos = $cleanupAssignment->evidences()->with('uploader')->get();

        return ApiResponse::success([
            'before' => CleanupEvidenceResource::collection($photos->where('image_type', CleanupEvidenceType::Before)->values())->resolve($request),
            'after' => CleanupEvidenceResource::collection($photos->where('image_type', CleanupEvidenceType::After)->values())->resolve($request),
        ], 'Cleanup evidence retrieved successfully');
    }

    public function store(StoreCleanupEvidenceRequest $request, CleanupAssignment $cleanupAssignment): JsonResponse
    {
        Gate::authorize('uploadEvidence', $cleanupAssignment);

        $type = CleanupEvidenceType::from($request->validated('image_type'));
        $saved = $this->evidence->store($cleanupAssignment, $request->user(), $type, $request->file('images', []),
            $request->safe()->only(['description', 'latitude', 'longitude', 'captured_at']));

        return ApiResponse::success(
            CleanupEvidenceResource::collection($saved->each->load('uploader'))->resolve($request),
            count($saved).' '.$type->value.' photo'.(count($saved) > 1 ? 's' : '').' uploaded',
            201,
        );
    }

    public function destroy(Request $request, CleanupAssignment $cleanupAssignment, int $evidenceId): JsonResponse
    {
        Gate::authorize('uploadEvidence', $cleanupAssignment);

        $photo = $cleanupAssignment->evidences()->findOrFail($evidenceId);
        $this->evidence->withdraw($photo, $request->user(), app(CleanupAssignmentPolicy::class)->manage($request->user()));

        return ApiResponse::success(null, 'Photo removed. It is kept in the audit record.');
    }
}
