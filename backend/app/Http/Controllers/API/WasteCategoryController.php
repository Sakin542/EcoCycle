<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\WasteCategory\IndexWasteCategoriesRequest;
use App\Http\Requests\WasteCategory\StoreWasteCategoryRequest;
use App\Http\Requests\WasteCategory\UpdateWasteCategoryRequest;
use App\Http\Resources\WasteCategoryResource;
use App\Http\Responses\ApiResponse;
use App\Models\WasteCategory;
use App\Services\WasteCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class WasteCategoryController extends Controller
{
    public function __construct(private readonly WasteCategoryService $categories) {}

    public function index(IndexWasteCategoriesRequest $request): JsonResponse
    {
        $filters = $request->validated();

        if ($request->filled('is_recyclable')) {
            $filters['is_recyclable'] = $request->boolean('is_recyclable');
        }

        return ApiResponse::paginated(
            $this->categories->paginate($filters, $this->canManage($request) && $request->boolean('include_inactive')),
            WasteCategoryResource::class,
            'Waste categories retrieved successfully',
        );
    }

    public function show(Request $request, WasteCategory $wasteCategory): JsonResponse
    {
        // Inactive categories are hidden (404, not 403) from everyone who cannot manage them.
        abort_unless(Gate::allows('view', $wasteCategory), 404);

        return ApiResponse::success(new WasteCategoryResource($wasteCategory), 'Waste category retrieved successfully');
    }

    public function store(StoreWasteCategoryRequest $request): JsonResponse
    {
        Gate::authorize('create', WasteCategory::class);

        $category = $this->categories->create($request->validated());

        return ApiResponse::success(new WasteCategoryResource($category), 'Waste category created successfully', 201);
    }

    public function update(UpdateWasteCategoryRequest $request, WasteCategory $wasteCategory): JsonResponse
    {
        Gate::authorize('update', $wasteCategory);

        $category = $this->categories->update($wasteCategory, $request->validated());

        return ApiResponse::success(new WasteCategoryResource($category), 'Waste category updated successfully');
    }

    public function destroy(WasteCategory $wasteCategory): JsonResponse
    {
        Gate::authorize('delete', $wasteCategory);

        $this->categories->delete($wasteCategory);

        return ApiResponse::success(null, 'Waste category deleted successfully');
    }

    private function canManage(Request $request): bool
    {
        return Gate::allows('manage', WasteCategory::class);
    }
}
