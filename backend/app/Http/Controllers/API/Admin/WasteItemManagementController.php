<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\CatalogStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\WasteCategory\UpdateCatalogStatusRequest;
use App\Http\Requests\WasteItem\IndexManagedWasteItemsRequest;
use App\Http\Requests\WasteItem\StoreWasteItemRequest;
use App\Http\Requests\WasteItem\UpdateWasteItemRequest;
use App\Http\Resources\WasteItemResource;
use App\Http\Responses\ApiResponse;
use App\Models\WasteItem;
use App\Services\WasteItemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

/** /admin/waste-items; routes require waste-categories.manage. */
class WasteItemManagementController extends Controller
{
    public function __construct(private readonly WasteItemService $items) {}

    public function index(IndexManagedWasteItemsRequest $request): JsonResponse
    {
        return ApiResponse::paginated($this->items->paginateManaged($request->validated()), WasteItemResource::class, 'Waste items retrieved successfully');
    }

    public function store(StoreWasteItemRequest $request): JsonResponse
    {
        $item = $this->items->create(Arr::except($request->validated(), ['image']), $request->file('image'));

        return ApiResponse::success(new WasteItemResource($item), 'Waste item created successfully', 201);
    }

    public function update(UpdateWasteItemRequest $request, WasteItem $wasteItem): JsonResponse
    {
        $item = $this->items->update(
            $wasteItem,
            Arr::except($request->validated(), ['image', 'remove_image']),
            $request->file('image'),
            $request->boolean('remove_image'),
        );

        return ApiResponse::success(new WasteItemResource($item), 'Waste item updated successfully');
    }

    public function status(UpdateCatalogStatusRequest $request, WasteItem $wasteItem): JsonResponse
    {
        $status = CatalogStatus::from($request->validated('status'));

        return ApiResponse::success(new WasteItemResource($this->items->setStatus($wasteItem, $status)), $status === CatalogStatus::Active ? 'Waste item activated' : 'Waste item deactivated');
    }

    /** Archives (soft deletes); past transactions keep the item. */
    public function destroy(WasteItem $wasteItem): JsonResponse
    {
        $this->items->archive($wasteItem);

        return ApiResponse::success(null, 'Waste item archived');
    }

    public function restore(WasteItem $wasteItem): JsonResponse
    {
        abort_unless($wasteItem->trashed(), 409, 'This item is not archived.');

        return ApiResponse::success(new WasteItemResource($this->items->restore($wasteItem)), 'Waste item restored');
    }
}
