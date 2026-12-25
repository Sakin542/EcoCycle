<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\WasteBank\MaterialPriceRequest;
use App\Http\Responses\ApiResponse;
use App\Models\MaterialPrice;
use App\Models\RecyclingCenter;
use App\Services\WasteBank\MaterialPriceService;
use App\Services\WasteBank\WasteBankNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /recycling-center/price-suggestions (STEP 19), material-prices.suggest: a manager suggests a
 * price for one of their own centers; an admin approves or rejects it. Another center = 404.
 */
class CenterPriceSuggestionController extends Controller
{
    public function __construct(private readonly MaterialPriceService $prices) {}

    public function index(Request $request): JsonResponse
    {
        $ids = $this->centerIds($request);
        $rows = MaterialPrice::query()->with(['category', 'item', 'center'])->whereIn('recycling_center_id', $ids ?: [0])
            ->where('source', 'suggestion')->orderByDesc('created_at')->limit(100)->get();

        return ApiResponse::success($rows->map(fn ($p) => $this->prices->present($p) + ['created_at' => $p->created_at?->toIso8601String(), 'decided_at' => ($p->approved_at ?? $p->decided_at)?->toIso8601String()])->values(),
            'Price suggestions retrieved successfully');
    }

    public function store(MaterialPriceRequest $request, WasteBankNotifier $notify): JsonResponse
    {
        $center = RecyclingCenter::query()->whereKey((int) $request->validated('recycling_center_id'))->where('manager_id', $request->user()->id)->first();
        abort_unless($center, 404);
        $p = $this->prices->suggest($request->user(), $center, $request->safe()->except(['confirm', 'recycling_center_id']));
        $notify->priceSuggested($p->load(['category', 'item', 'center']));

        return ApiResponse::success($this->prices->present($p), 'Suggestion sent to the admins', 201);
    }

    /** @return list<int> */
    private function centerIds(Request $request): array
    {
        return RecyclingCenter::query()->where('manager_id', $request->user()->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
