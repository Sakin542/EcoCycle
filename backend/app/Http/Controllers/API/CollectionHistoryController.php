<?php

namespace App\Http\Controllers\API;

use App\Enums\CollectionRequestStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\IndexCollectionRequestsRequest;
use App\Http\Resources\CollectionRequestResource;
use App\Http\Responses\ApiResponse;
use App\Models\Collection;
use App\Models\CollectionRequest;
use App\Services\CollectionRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Collection history (STEP 10): GET /collection-history and /collections/{id} for the
 * resident's own pickups; GET /admin/collection-history for staff, with totals for reporting.
 */
class CollectionHistoryController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly CollectionRequestService $requests) {}

    public function index(IndexCollectionRequestsRequest $request): JsonResponse
    {
        return $this->paginated($this->requests->paginate($request->validated(), $request->user()), $request,
            fn ($r) => (new CollectionRequestResource($r))->resolve($request), 'Collection history retrieved successfully');
    }

    /** One pickup with its runs, history, missed reports and the notifications sent about it. */
    public function show(Request $request, CollectionRequest $collectionRequest): JsonResponse
    {
        Gate::authorize('update', $collectionRequest);
        $detail = (new CollectionRequestResource($this->requests->loadDetail($collectionRequest, staff: false)))->resolve($request);

        $detail['notifications'] = $request->user()->appNotifications()
            ->where('data->collection_request_id', $collectionRequest->id)
            ->latest('id')->limit(30)->get(['id', 'title', 'message', 'read_at', 'created_at'])
            ->map(fn ($n) => ['id' => $n->id, 'title' => $n->title, 'message' => $n->message, 'read' => $n->read_at !== null, 'created_at' => $n->created_at?->toIso8601String()]);

        return ApiResponse::success($detail, 'Collection retrieved successfully');
    }

    public function adminIndex(IndexCollectionRequestsRequest $request): JsonResponse
    {
        $page = $this->requests->paginate($request->validated());

        $response = $this->paginated($page, $request, fn ($r) => (new CollectionRequestResource($r))->forStaff()->resolve($request), 'Collection history retrieved successfully');
        $body = $response->getData(true);
        $body['meta']['summary'] = [
            'by_status' => CollectionRequest::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'),
            'collected_kg' => (float) Collection::query()->whereIn('collection_status', ['collected', 'partially_collected', 'delivered'])->sum('actual_weight'),
            'completed' => CollectionRequest::query()->where('status', CollectionRequestStatus::Completed->value)->count(),
        ];

        return response()->json($body);
    }
}
