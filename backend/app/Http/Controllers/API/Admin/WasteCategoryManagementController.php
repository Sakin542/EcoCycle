<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\CatalogStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\WasteCategory\IndexManagedWasteCategoriesRequest;
use App\Http\Requests\WasteCategory\StoreWasteCategoryRequest;
use App\Http\Requests\WasteCategory\UpdateCatalogStatusRequest;
use App\Http\Requests\WasteCategory\UpdateWasteCategoryRequest;
use App\Http\Resources\WasteCategoryResource;
use App\Http\Responses\ApiResponse;
use App\Models\WasteCategory;
use App\Services\WasteCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

/** /admin/waste-categories; routes require waste-categories.manage. */
class WasteCategoryManagementController extends Controller
{
    public function __construct(private readonly WasteCategoryService $categories) {}

    public function index(IndexManagedWasteCategoriesRequest $request): JsonResponse
    {
        return ApiResponse::paginated($this->categories->paginateManaged($request->validated()), WasteCategoryResource::class, 'Waste categories retrieved successfully');
    }

    public function show(WasteCategory $wasteCategory): JsonResponse
    {
        return ApiResponse::success(
            new WasteCategoryResource($this->categories->loadManagedCounts($wasteCategory)),
            'Waste category retrieved successfully',
            meta: ['history' => $this->categories->historyCounts($wasteCategory)],
        );
    }

    public function store(StoreWasteCategoryRequest $request): JsonResponse
    {
        $category = $this->categories->create(Arr::except($request->validated(), ['image']), $request->file('image'));

        return ApiResponse::success(new WasteCategoryResource($category), 'Waste category created successfully', 201);
    }

    public function update(UpdateWasteCategoryRequest $request, WasteCategory $wasteCategory): JsonResponse
    {
        $category = $this->categories->update(
            $wasteCategory,
            Arr::except($request->validated(), ['image', 'remove_image']),
            $request->file('image'),
            $request->boolean('remove_image'),
        );

        return ApiResponse::success(new WasteCategoryResource($category), 'Waste category updated successfully');
    }

    public function status(UpdateCatalogStatusRequest $request, WasteCategory $wasteCategory): JsonResponse
    {
        $status = CatalogStatus::from($request->validated('status'));
        $category = $this->categories->setStatus($wasteCategory, $status);

        return ApiResponse::success(new WasteCategoryResource($category), $status === CatalogStatus::Active ? 'Waste category activated' : 'Waste category deactivated');
    }

    /** Archives (soft deletes). Historical records keep their category; nothing is hard deleted. */
    public function destroy(WasteCategory $wasteCategory): JsonResponse
    {
        $history = $this->categories->historyCounts($wasteCategory);
        $this->categories->archive($wasteCategory);

        return ApiResponse::success(null, 'Waste category archived', meta: ['history' => $history]);
    }

    public function restore(WasteCategory $wasteCategory): JsonResponse
    {
        abort_unless($wasteCategory->trashed(), 409, 'This category is not archived.');

        return ApiResponse::success(new WasteCategoryResource($this->categories->restore($wasteCategory)), 'Waste category restored as inactive');
    }
}
