<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\StoreMissedPickupRequest;
use App\Http\Resources\MissedPickupResource;
use App\Http\Responses\ApiResponse;
use App\Models\MissedPickupReport;
use App\Services\CollectionSchedulingService;
use App\Services\MissedPickupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** A resident's missed pickup reports (STEP 10). */
class MissedPickupController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly MissedPickupService $missed) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['status' => ['nullable', 'string', 'max:20'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:50']]);

        return $this->paginated($this->missed->paginate($filters, $request->user()), $request,
            fn ($r) => (new MissedPickupResource($r))->resolve($request), 'Missed pickup reports retrieved successfully');
    }

    /** The resident's pickups that can be reported as missed right now. */
    public function eligible(Request $request, CollectionSchedulingService $scheduling): JsonResponse
    {
        return ApiResponse::success($this->missed->reportableRequests($request->user())->map(fn ($r) => [
            'id' => $r->id,
            'request_code' => $r->request_code,
            'status' => $r->status->value,
            'status_label' => $r->status->label(),
            'when' => $scheduling->when($r),
            'category' => $r->category?->name,
        ])->values(), 'Reportable pickups retrieved successfully');
    }

    public function store(StoreMissedPickupRequest $request): JsonResponse
    {
        $report = $this->missed->report($request->user(), $request->validated(), $request->file('image'));

        return ApiResponse::success(new MissedPickupResource($report->load(['collectionRequest.timeSlot', 'collectionRequest.category'])), 'Thank you. We will look into the missed pickup.', 201);
    }

    public function show(MissedPickupReport $missedPickup): JsonResponse
    {
        Gate::authorize('view', $missedPickup);

        return ApiResponse::success(new MissedPickupResource($missedPickup->load(['collectionRequest.timeSlot', 'collectionRequest.category', 'reviewer'])), 'Missed pickup report retrieved successfully');
    }
}
