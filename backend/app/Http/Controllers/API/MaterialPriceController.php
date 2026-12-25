<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\WasteBank\MaterialPriceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /material-prices (STEP 19), every signed-in user: today's price list, the 30-day history of
 * one material and the value calculator (always marked as an estimate).
 */
class MaterialPriceController extends Controller
{
    public function __construct(private readonly MaterialPriceService $prices) {}

    public function today(Request $request): JsonResponse
    {
        $f = $request->validate([
            'waste_category_id' => ['nullable', 'integer', 'min:1'],
            'recycling_center_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return ApiResponse::success([
            'date' => $this->prices->today(),
            'currency' => config('ecocycle.waste_bank.currency'),
            'prices' => $this->prices->todayList($f['waste_category_id'] ?? null, $f['recycling_center_id'] ?? null),
        ], 'Material prices retrieved successfully');
    }

    public function history(Request $request): JsonResponse
    {
        $f = $request->validate([
            'waste_category_id' => ['required', 'integer', 'min:1'],
            'waste_item_id' => ['nullable', 'integer', 'min:1'],
            'recycling_center_id' => ['nullable', 'integer', 'min:1'],
            'days' => ['nullable', 'integer', 'min:7', 'max:90'],
        ]);

        return ApiResponse::success($this->prices->history(
            (int) $f['waste_category_id'], $f['waste_item_id'] ?? null, $f['recycling_center_id'] ?? null,
            (int) ($f['days'] ?? config('ecocycle.waste_bank.price_history_days', 30)),
        ), 'Price history retrieved successfully');
    }

    public function estimate(Request $request): JsonResponse
    {
        $f = $request->validate([
            'waste_category_id' => ['required', 'integer', 'min:1'],
            'waste_item_id' => ['nullable', 'integer', 'min:1'],
            'recycling_center_id' => ['nullable', 'integer', 'min:1'],
            'grade' => ['required', 'in:A,B,C'],
            'weight_kg' => ['required', 'string', 'regex:/^\d{1,6}(\.\d{1,2})?$/'],
        ], ['weight_kg.regex' => 'Enter the weight in kg with at most 2 decimals.']);

        return ApiResponse::success($this->prices->estimate(
            (int) $f['waste_category_id'], $f['waste_item_id'] ?? null, $f['recycling_center_id'] ?? null, $f['grade'], $f['weight_kg'],
        ), 'Estimate calculated');
    }
}
