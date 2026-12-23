<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Route\AssignCollectionRouteRequest;
use App\Http\Requests\Route\ReorderRouteRequest;
use App\Http\Requests\Route\StoreCollectionRouteRequest;
use App\Http\Requests\Route\UpdateCollectionRouteRequest;
use App\Http\Resources\CollectionRequestResource;
use App\Http\Resources\CollectionRouteResource;
use App\Http\Responses\ApiResponse;
use App\Models\CollectionRoute;
use App\Services\Routing\CollectionRouteService;
use App\Services\Routing\CollectorRouteService;
use App\Services\Routing\RouteStatisticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** /admin/collection-routes (STEP 13); routes require routes.manage. */
class CollectionRouteController extends Controller
{
    use PaginatesResources;

    public function __construct(
        private readonly CollectionRouteService $routes,
        private readonly CollectorRouteService $collectorRoutes,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable'],
            'status.*' => ['string'],
            'collector_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->paginated($this->routes->paginate($filters), $request,
            fn ($r) => (new CollectionRouteResource($r))->resolve($request), 'Routes retrieved successfully');
    }

    /** Scheduled pickups on a date (and slot) that are on no active route, filterable by area. */
    public function unrouted(Request $request): JsonResponse
    {
        $v = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'pickup_time_slot_id' => ['nullable', 'integer', 'min:1'],
            'area' => ['nullable', 'string', 'max:100'],
        ]);

        return ApiResponse::success($this->routes->unrouted($v['date'], $v['pickup_time_slot_id'] ?? null, $v['area'] ?? null)
            ->map(fn ($r) => (new CollectionRequestResource($r))->forStaff()->resolve($request))->values(), 'Unrouted pickups retrieved successfully');
    }

    public function store(StoreCollectionRouteRequest $request): JsonResponse
    {
        $route = $this->routes->create($request->user(), $request->validated());

        return ApiResponse::success($this->present($route, $request), 'Route created', 201);
    }

    public function show(Request $request, CollectionRoute $collectionRoute): JsonResponse
    {
        return ApiResponse::success($this->present($collectionRoute, $request), 'Route retrieved successfully');
    }

    public function update(UpdateCollectionRouteRequest $request, CollectionRoute $collectionRoute): JsonResponse
    {
        $route = $this->routes->update($collectionRoute, $request->user(), $request->validated());

        return ApiResponse::success($this->present($route, $request), 'Route updated');
    }

    /** The optimizer's suggestion (not saved). Accept it by sending stop_ids to reorder. */
    public function optimize(CollectionRoute $collectionRoute): JsonResponse
    {
        return ApiResponse::success($this->routes->optimizePreview($collectionRoute), 'Suggested order (estimate)');
    }

    public function reorder(ReorderRouteRequest $request, CollectionRoute $collectionRoute): JsonResponse
    {
        $route = $this->routes->reorder($collectionRoute, $request->validated('stop_ids'));

        return ApiResponse::success($this->present($route, $request), 'Stop order saved');
    }

    public function assign(AssignCollectionRouteRequest $request, CollectionRoute $collectionRoute): JsonResponse
    {
        $v = $request->validated();
        $route = $this->routes->assign($collectionRoute, $request->user(), isset($v['collector_id']) ? (int) $v['collector_id'] : null,
            isset($v['vehicle_id']) ? (int) $v['vehicle_id'] : null, $v['notes'] ?? null);

        return ApiResponse::success($this->present($route, $request), 'Route assigned');
    }

    public function cancel(Request $request, CollectionRoute $collectionRoute): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $route = $this->routes->cancel($collectionRoute, $request->user(), $v['reason']);

        return ApiResponse::success($this->present($route, $request), 'Route cancelled');
    }

    public function progress(CollectionRoute $collectionRoute): JsonResponse
    {
        return ApiResponse::success($this->routes->progress($collectionRoute->load('stops')), 'Route progress retrieved successfully');
    }

    /** Polled every 20–30 s by the route page: progress, stop statuses and the live position. Own rate limit. */
    public function live(CollectionRoute $collectionRoute): JsonResponse
    {
        $collectionRoute->load(['stops', 'livePosition']);

        return ApiResponse::success([
            'status' => $collectionRoute->status->value,
            'progress' => $this->routes->progress($collectionRoute),
            'stops' => $collectionRoute->stops->map(fn ($s) => ['id' => $s->id, 'status' => $s->status->value, 'arrived_at' => $s->arrived_at?->toIso8601String(), 'finished_at' => $s->finished_at?->toIso8601String()])->values(),
            'live_position' => $this->collectorRoutes->livePosition($collectionRoute),
            'location_sharing' => $collectionRoute->location_consent_at !== null,
        ], 'Live route status');
    }

    public function statistics(Request $request, RouteStatisticsService $stats): JsonResponse
    {
        $v = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'collector_id' => ['nullable', 'integer'],
        ]);
        $today = Carbon::now(config('ecocycle.collection.timezone'));
        $v['from'] ??= $today->copy()->subDays(29)->toDateString();
        $v['to'] ??= $today->toDateString();

        return ApiResponse::success($stats->onTime($v), 'Route statistics retrieved successfully');
    }

    /** @return array<string, mixed> */
    private function present(CollectionRoute $route, Request $request): array
    {
        return (new CollectionRouteResource($this->routes->loadDetail($route)))->resolve($request);
    }
}
