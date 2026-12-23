<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\IndexCollectionRequestsRequest;
use App\Http\Requests\Collection\StoreCollectionRequest;
use App\Http\Requests\Collection\UpdateCollectionRequest;
use App\Http\Resources\CollectionRequestResource;
use App\Http\Responses\ApiResponse;
use App\Models\CollectionRequest;
use App\Services\CollectionAssignmentService;
use App\Services\CollectionRequestService;
use App\Services\CollectionSchedulingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** A resident's own pickup requests (STEP 10). Others' requests answer 404. */
class CollectionRequestController extends Controller
{
    use PaginatesResources;

    public function __construct(
        private readonly CollectionRequestService $requests,
        private readonly CollectionSchedulingService $scheduling,
    ) {}

    public function index(IndexCollectionRequestsRequest $request): JsonResponse
    {
        return $this->paginated($this->requests->paginate($request->validated(), $request->user()), $request,
            fn ($r) => (new CollectionRequestResource($r))->resolve($request), 'Collection requests retrieved successfully');
    }

    public function store(StoreCollectionRequest $request): JsonResponse
    {
        $created = $this->requests->create($request->user(), $request->validated(), $this->scheduling);

        return ApiResponse::success(new CollectionRequestResource($this->requests->loadDetail($created, staff: false)), 'Pickup requested. We will confirm it soon.', 201);
    }

    public function show(CollectionRequest $collectionRequest): JsonResponse
    {
        Gate::authorize('update', $collectionRequest);

        return ApiResponse::success(new CollectionRequestResource($this->requests->loadDetail($collectionRequest, staff: false)), 'Collection request retrieved successfully');
    }

    public function update(UpdateCollectionRequest $request, CollectionRequest $collectionRequest): JsonResponse
    {
        Gate::authorize('update', $collectionRequest);
        $updated = $this->requests->update($collectionRequest, $request->user(), $request->validated(), $this->scheduling);

        return ApiResponse::success(new CollectionRequestResource($this->requests->loadDetail($updated, staff: false)), 'Pickup request updated');
    }

    /** Cancels the request (it is kept in the history, never deleted). */
    public function destroy(Request $request, CollectionRequest $collectionRequest, CollectionAssignmentService $assignments): JsonResponse
    {
        Gate::authorize('delete', $collectionRequest);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;
        $cancelled = $this->requests->cancel($collectionRequest, $request->user(), $reason, $assignments);

        return ApiResponse::success(new CollectionRequestResource($this->requests->loadDetail($cancelled, staff: false)), 'Pickup cancelled');
    }
}
