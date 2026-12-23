<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Route\FinishRouteRequest;
use App\Http\Requests\Route\RoutePositionRequest;
use App\Http\Requests\Route\RouteStopActionRequest;
use App\Http\Resources\CollectionRouteResource;
use App\Http\Responses\ApiResponse;
use App\Models\CollectionRoute;
use App\Models\CollectionRouteStop;
use App\Services\Routing\CollectionRouteService;
use App\Services\Routing\CollectorRouteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** /collector/routes (STEP 13): the signed-in collector's own routes. CollectionRoutePolicy answers 404 for others'. */
class CollectorRouteController extends Controller
{
    use PaginatesResources;

    public function __construct(
        private readonly CollectorRouteService $service,
        private readonly CollectionRouteService $routes,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['scope' => ['nullable', 'in:today,upcoming,history'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $collector = $request->user()->collector()->first();
        if (! $collector) {
            return ApiResponse::error(CollectorProfileController::NO_PROFILE, 404);
        }

        return $this->paginated($this->service->paginateFor($collector, $filters), $request,
            fn ($r) => (new CollectionRouteResource($r))->forCollector()->resolve($request), 'Your routes retrieved successfully');
    }

    public function show(Request $request, CollectionRoute $collectionRoute): JsonResponse
    {
        Gate::authorize('view', $collectionRoute);

        return ApiResponse::success($this->present($collectionRoute, $request), 'Route retrieved successfully');
    }

    public function start(Request $request, CollectionRoute $collectionRoute): JsonResponse
    {
        Gate::authorize('work', $collectionRoute);

        return ApiResponse::success($this->present($this->service->start($collectionRoute, $request->user()), $request), 'Route started');
    }

    public function stop(RouteStopActionRequest $request, CollectionRoute $collectionRoute, CollectionRouteStop $stop): JsonResponse
    {
        Gate::authorize('work', $collectionRoute);
        $route = $this->service->stopAction($collectionRoute, $stop, $request->user(), $request->validated('action'),
            $request->safe()->except(['action', 'photo']), $request->file('photo'));

        return ApiResponse::success($this->present($route, $request), 'Stop updated');
    }

    public function finish(FinishRouteRequest $request, CollectionRoute $collectionRoute): JsonResponse
    {
        Gate::authorize('work', $collectionRoute);

        return ApiResponse::success($this->present($this->service->finish($collectionRoute, $request->user(), $request->validated('reasons') ?? []), $request), 'Route finished');
    }

    /** Own rate limit (route-positions). Answers stored: false when the update was ignored (too soon / older). */
    public function position(RoutePositionRequest $request, CollectionRoute $collectionRoute): JsonResponse
    {
        Gate::authorize('work', $collectionRoute);
        $v = $request->validated();
        $result = $this->service->recordPosition($collectionRoute, [
            'latitude' => (float) $v['latitude'], 'longitude' => (float) $v['longitude'],
            'accuracy' => isset($v['accuracy']) ? (float) $v['accuracy'] : null, 'recorded_at' => $v['recorded_at'], 'consent' => true,
        ]);

        return ApiResponse::success(['stored' => $result['stored'], 'recorded_at' => $result['position']?->recorded_at?->toIso8601String()],
            $result['stored'] ? 'Location shared' : 'Location update skipped (sent too soon)');
    }

    public function stopSharing(CollectionRoute $collectionRoute): JsonResponse
    {
        Gate::authorize('work', $collectionRoute);
        $this->service->stopSharing($collectionRoute);

        return ApiResponse::success(null, 'Location sharing stopped and your last position deleted');
    }

    /** @return array<string, mixed> */
    private function present(CollectionRoute $route, Request $request): array
    {
        return (new CollectionRouteResource($this->routes->loadDetail($route)))->forCollector()->resolve($request);
    }
}
