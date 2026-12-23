<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\WasteTransaction;
use App\Services\UserImpactService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in user's own waste: what they handed over, by category and over time. */
class MyWasteController extends Controller
{
    public function __construct(private readonly UserImpactService $impact) {}

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'days' => ['nullable', 'integer', 'in:7,14,30'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $user = $request->user();
        $page = $this->impact->wasteEntries($user, $v['per_page'] ?? 15);

        return ApiResponse::success(
            $this->impact->waste($user, (int) ($v['days'] ?? 7)) + ['entries' => $page->getCollection()->map(fn (WasteTransaction $t) => [
                'id' => $t->id,
                'category' => $t->category ? ['name' => $t->category->name, 'slug' => $t->category->slug] : null,
                'item' => $t->item?->name,
                'quantity' => (float) $t->quantity,
                'unit' => $t->unit?->value,
                'type' => $t->transaction_type?->value,
                'collection_request_id' => $t->collection?->collection_request_id,
                'date' => $t->transaction_date?->toIso8601String(),
            ])->values()],
            'Your waste retrieved successfully',
            meta: ['pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]],
        );
    }
}
