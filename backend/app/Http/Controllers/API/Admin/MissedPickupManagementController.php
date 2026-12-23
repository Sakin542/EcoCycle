<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\MissedPickupStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\ReviewMissedPickupRequest;
use App\Http\Resources\MissedPickupResource;
use App\Http\Responses\ApiResponse;
use App\Models\MissedPickupReport;
use App\Services\MissedPickupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /admin/missed-pickups (STEP 10); requires pickups.manage. */
class MissedPickupManagementController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly MissedPickupService $missed) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'max:20'], 'reason' => ['nullable', 'string', 'max:30'],
            'search' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->paginated($this->missed->paginate($filters), $request, fn ($r) => (new MissedPickupResource($r))->resolve($request), 'Missed pickup reports retrieved successfully');
    }

    public function review(ReviewMissedPickupRequest $request, MissedPickupReport $missedPickup): JsonResponse
    {
        $report = $this->missed->review($missedPickup, $request->user(), MissedPickupStatus::from($request->validated('status')), $request->validated('review_notes'));

        return ApiResponse::success(new MissedPickupResource($report->load(['collectionRequest.timeSlot', 'reviewer', 'user'])), "Report {$report->status->label()}");
    }

    public function resolve(ReviewMissedPickupRequest $request, MissedPickupReport $missedPickup): JsonResponse
    {
        $report = $this->missed->resolve($missedPickup, $request->user(), $request->validated());

        return ApiResponse::success(new MissedPickupResource($report->load(['collectionRequest.timeSlot', 'reviewer', 'user'])), "Report {$report->status->label()}");
    }
}
