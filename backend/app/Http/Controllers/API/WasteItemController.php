<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\WasteItem\IndexWasteItemsRequest;
use App\Http\Resources\WasteItemResource;
use App\Http\Responses\ApiResponse;
use App\Services\WasteItemService;
use Illuminate\Http\JsonResponse;

/** Public waste items: active items in active categories. */
class WasteItemController extends Controller
{
    public function __construct(private readonly WasteItemService $items) {}

    public function index(IndexWasteItemsRequest $request): JsonResponse
    {
        return ApiResponse::paginated($this->items->paginatePublic($request->validated()), WasteItemResource::class, 'Waste items retrieved successfully');
    }

    public function show(int $id): JsonResponse
    {
        $item = $this->items->findPublic($id) ?? abort(404, 'Waste item not found.');

        return ApiResponse::success(new WasteItemResource($item), 'Waste item retrieved successfully');
    }
}
