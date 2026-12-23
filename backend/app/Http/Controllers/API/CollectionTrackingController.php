<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\CollectionRequest;
use App\Services\Routing\CollectorRouteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * GET /collection-requests/{id}/tracking (STEP 13): the resident's own pickup only (404 for
 * others). Status, stops before theirs, an arrival window and the last update time; never
 * the collector's position, the route or other addresses. Own rate limit (route-live).
 */
class CollectionTrackingController extends Controller
{
    public function show(CollectionRequest $collectionRequest, CollectorRouteService $routes): JsonResponse
    {
        Gate::authorize('update', $collectionRequest);

        return ApiResponse::success($routes->tracking($collectionRequest), 'Pickup tracking retrieved successfully');
    }
}
