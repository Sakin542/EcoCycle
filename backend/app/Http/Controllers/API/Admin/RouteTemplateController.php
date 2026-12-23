<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Route\RouteTemplateRequest;
use App\Http\Resources\CollectionRouteResource;
use App\Http\Resources\RouteTemplateResource;
use App\Http\Responses\ApiResponse;
use App\Models\RouteTemplate;
use App\Services\Routing\CollectionRouteService;
use App\Services\Routing\RouteTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /admin/collection-routes/templates (STEP 13); routes require routes.manage. */
class RouteTemplateController extends Controller
{
    public function __construct(private readonly RouteTemplateService $templates) {}

    public function index(Request $request): JsonResponse
    {
        $list = RouteTemplate::query()->with(['areas', 'timeSlot', 'preferredCollector.user', 'preferredVehicle'])->withCount('routes')->orderBy('name')->get();

        return ApiResponse::success(RouteTemplateResource::collection($list)->resolve($request), 'Route templates retrieved successfully');
    }

    public function store(RouteTemplateRequest $request): JsonResponse
    {
        $template = $this->templates->save(null, $request->user(), $request->validated());

        return ApiResponse::success(new RouteTemplateResource($template->load(['timeSlot', 'preferredCollector.user', 'preferredVehicle'])), 'Template saved', 201);
    }

    public function update(RouteTemplateRequest $request, RouteTemplate $routeTemplate): JsonResponse
    {
        $template = $this->templates->save($routeTemplate, $request->user(), $request->validated());

        return ApiResponse::success(new RouteTemplateResource($template->load(['timeSlot', 'preferredCollector.user', 'preferredVehicle'])), 'Template saved. Routes already made from it are not changed.');
    }

    /** Makes (or returns) the draft route for a date. Never makes two for the same date. */
    public function generate(Request $request, RouteTemplate $routeTemplate, CollectionRouteService $routes): JsonResponse
    {
        $v = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        ['route' => $route, 'created' => $created] = $this->templates->generate($routeTemplate, $request->user(), $v['date']);

        return ApiResponse::success(
            (new CollectionRouteResource($routes->loadDetail($route)))->resolve($request) + ['created' => $created],
            $created ? "Draft route created with {$route->stops()->count()} pickups" : 'A route from this template already exists for that date',
            $created ? 201 : 200,
        );
    }
}
