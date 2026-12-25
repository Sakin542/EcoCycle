<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\WasteBank\RedemptionRequest;
use App\Http\Responses\ApiResponse;
use App\Models\WasteBankRedemption;
use App\Services\WasteBank\RedemptionService;
use App\Services\WasteBankService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /waste-bank/redemptions (STEP 19), residents: their own payout requests (list, create with the
 * password, cancel while pending, a new cash code). Another resident's request answers 404.
 */
class WasteBankRedemptionController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly RedemptionService $redemptions, private readonly WasteBankService $banks) {}

    public function index(Request $request): JsonResponse
    {
        $bank = $this->banks->accountFor($request->user());
        $page = WasteBankRedemption::query()->where('waste_bank_id', $bank->id)->with(['center:id,name', 'histories'])->latest('id')->paginate(20);

        return $this->paginated($page, $request, fn ($r) => $this->redemptions->present($r), 'Payout requests retrieved successfully');
    }

    public function show(Request $request, WasteBankRedemption $redemption): JsonResponse
    {
        $this->own($request, $redemption);

        return ApiResponse::success($this->redemptions->present($redemption->load(['center:id,name', 'histories'])), 'Payout request retrieved successfully');
    }

    public function store(RedemptionRequest $request): JsonResponse
    {
        $r = $this->redemptions->request($request->user(), $request->validated());

        return ApiResponse::success($this->redemptions->present($r->load(['center:id,name', 'histories'])), 'Payout requested. The amount is on hold until it is paid.', 201);
    }

    public function cancel(Request $request, WasteBankRedemption $redemption): JsonResponse
    {
        $this->own($request, $redemption);

        return ApiResponse::success($this->redemptions->present($this->redemptions->cancel($redemption, $request->user())->load(['center:id,name', 'histories'])), 'Payout cancelled. The amount is available again.');
    }

    public function cashCode(Request $request, WasteBankRedemption $redemption): JsonResponse
    {
        $this->own($request, $redemption);

        return ApiResponse::success($this->redemptions->newCashCode($redemption, $request->user()), 'Show this code at the center. It is shown only now.');
    }

    private function own(Request $request, WasteBankRedemption $r): void
    {
        abort_unless((int) $r->bank?->user_id === (int) $request->user()->id, 404);
    }
}
