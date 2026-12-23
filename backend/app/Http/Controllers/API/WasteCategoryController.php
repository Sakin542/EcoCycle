<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\WasteCategory\IndexWasteCategoriesRequest;
use App\Http\Requests\WasteItem\IndexWasteItemsRequest;
use App\Http\Resources\WasteCategoryResource;
use App\Http\Resources\WasteItemResource;
use App\Http\Responses\ApiResponse;
use App\Models\WasteCategory;
use App\Services\WasteCategoryService;
use App\Services\WasteItemService;
use Illuminate\Http\JsonResponse;

/** Public waste catalogue: active categories only, looked up by slug. No sign-in needed. */
class WasteCategoryController extends Controller
{
    public function __construct(
        private readonly WasteCategoryService $categories,
        private readonly WasteItemService $items,
    ) {}

    public function index(IndexWasteCategoriesRequest $request): JsonResponse
    {
        return ApiResponse::paginated(
            $this->categories->paginatePublic($request->validated()),
            WasteCategoryResource::class,
            'Waste categories retrieved successfully',
        );
    }

    public function show(string $slug): JsonResponse
    {
        return ApiResponse::success(new WasteCategoryResource($this->find($slug)), 'Waste category retrieved successfully');
    }

    public function items(IndexWasteItemsRequest $request, string $slug): JsonResponse
    {
        return ApiResponse::paginated(
            $this->items->paginatePublic($request->validated(), $this->find($slug)),
            WasteItemResource::class,
            'Waste items retrieved successfully',
        );
    }

    /** Inactive and archived categories answer 404, the same as missing ones. */
    private function find(string $slug): WasteCategory
    {
        return $this->categories->findPublic($slug) ?? abort(404, 'Waste category not found.');
    }
}
