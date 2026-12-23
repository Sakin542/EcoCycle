<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cleanup\IndexCleanupAssignmentsRequest;
use App\Http\Requests\Cleanup\SubmitCleanupCompletionRequest;
use App\Http\Requests\Cleanup\UpdateCleanupStatusRequest;
use App\Http\Resources\CleanupAssignmentResource;
use App\Http\Responses\ApiResponse;
use App\Models\CleanupAssignment;
use App\Policies\CleanupAssignmentPolicy;
use App\Services\CleanupAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * /cleanup-assignments (STEP 09): the collector's own jobs, and job actions shared by the
 * assigned collector and staff. CleanupAssignmentPolicy decides who may do what.
 */
class CleanupAssignmentController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly CleanupAssignmentService $cleanups) {}

    /** Jobs assigned to the signed-in collector. */
    public function index(IndexCleanupAssignmentsRequest $request): JsonResponse
    {
        $page = $this->cleanups->paginate($request->validated(), collector: $request->user());

        return $this->paginated($page, $request, fn ($a) => (new CleanupAssignmentResource($a))->resolve($request), 'Your cleanup assignments retrieved successfully');
    }

    public function show(CleanupAssignment $cleanupAssignment): JsonResponse
    {
        Gate::authorize('view', $cleanupAssignment);

        return ApiResponse::success(new CleanupAssignmentResource($this->cleanups->loadDetail($cleanupAssignment)), 'Cleanup assignment retrieved successfully');
    }

    public function status(UpdateCleanupStatusRequest $request, CleanupAssignment $cleanupAssignment): JsonResponse
    {
        Gate::authorize('updateStatus', $cleanupAssignment);
        $staff = app(CleanupAssignmentPolicy::class)->manage($request->user());

        $assignment = $this->cleanups->changeStatus($cleanupAssignment, $request->user(), $request->validated(), $staff);

        return ApiResponse::success(new CleanupAssignmentResource($assignment), "Cleanup {$assignment->status->label()}");
    }

    public function submitCompletion(SubmitCleanupCompletionRequest $request, CleanupAssignment $cleanupAssignment): JsonResponse
    {
        Gate::authorize('work', $cleanupAssignment);

        $assignment = $this->cleanups->submitCompletion($cleanupAssignment, $request->user(), $request->validated('completion_notes'));

        return ApiResponse::success(new CleanupAssignmentResource($assignment), 'Cleanup submitted. Our team will check it.');
    }
}
