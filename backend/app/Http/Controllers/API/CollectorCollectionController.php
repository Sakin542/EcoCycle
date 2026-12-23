<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\CollectorProgressRequest;
use App\Http\Requests\Collector\CompletePickupRequest;
use App\Http\Resources\CollectionResource;
use App\Http\Responses\ApiResponse;
use App\Models\Collection;
use App\Services\CollectionAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** /collector/collections (STEP 10): the signed-in collector's pickups and progress updates. */
class CollectorCollectionController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly CollectionAssignmentService $assignments) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['scope' => ['nullable', 'in:today,upcoming,history,past'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $collector = $request->user()->collector()->first();
        if (! $collector) {
            return ApiResponse::error(CollectorProfileController::NO_PROFILE, 404);
        }

        return $this->paginated($this->assignments->paginateForCollector($collector, $filters), $request,
            fn ($c) => (new CollectionResource($c))->resolve($request), 'Your collections retrieved successfully');
    }

    public function show(Collection $collection): JsonResponse
    {
        Gate::authorize('view', $collection);

        return ApiResponse::success(new CollectionResource($collection->load([
            'collectionRequest' => fn ($q) => $q->with(['category', 'item', 'address', 'timeSlot', 'user']), 'vehicle', 'timeSlot', 'trackingEvents',
        ])), 'Collection retrieved successfully');
    }

    /** STEP 11: mark collected with weight + proof photo, or resend a rejected proof. */
    public function complete(CompletePickupRequest $request, Collection $collection): JsonResponse
    {
        Gate::authorize('updateProgress', $collection);
        $run = $this->assignments->complete($collection, $request->user(), $request->safe()->except('photo'), $request->file('photo'));

        return ApiResponse::success(new CollectionResource($run->load([
            'collectionRequest' => fn ($q) => $q->with(['category', 'item', 'address', 'timeSlot', 'user']), 'vehicle', 'timeSlot', 'trackingEvents',
        ])), $run->wasChanged('collection_status') || $run->verification_status?->value === 'pending' ? 'Pickup recorded. Staff will check the proof.' : 'Pickup updated');
    }

    public function status(CollectorProgressRequest $request, Collection $collection): JsonResponse
    {
        Gate::authorize('updateProgress', $collection);
        $run = $this->assignments->collectorUpdate($collection, $request->user(), $request->validated(), $request->file('proof_image'));

        return ApiResponse::success(new CollectionResource($run->load([
            'collectionRequest' => fn ($q) => $q->with(['category', 'item', 'address', 'timeSlot', 'user']), 'vehicle', 'timeSlot', 'trackingEvents',
        ])), "Collection {$run->collection_status->label()}");
    }
}
