<?php

namespace App\Http\Controllers\API;

use App\Enums\RedemptionMethod;
use App\Enums\WasteBankRedemptionStatus;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\WasteBankRedemption;
use App\Services\WasteBank\RedemptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /recycling-center/redemptions (STEP 19), waste-bank.pay-cash: approved cash payouts at the
 * manager's own centers only. Find by code, then confirm with the resident's 6-digit code.
 */
class CenterRedemptionController extends Controller
{
    public function __construct(private readonly RedemptionService $redemptions) {}

    public function index(Request $request): JsonResponse
    {
        $rows = WasteBankRedemption::query()->with(['center:id,name', 'bank.user:id,name'])->where('method', RedemptionMethod::CashAtCenter->value)
            ->whereIn('recycling_center_id', $this->redemptions->managedCenterIds($request->user()) ?: [0])
            ->whereIn('status', [WasteBankRedemptionStatus::Approved->value, WasteBankRedemptionStatus::Paid->value])
            ->latest('id')->limit(50)->get();

        return ApiResponse::success($rows->map(fn ($r) => $this->row($r))->values(), 'Cash payouts retrieved successfully');
    }

    public function find(Request $request): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'max:20']])['code'];
        $r = $this->redemptions->findForCenter($request->user(), $code)->load(['center:id,name', 'bank.user:id,name']);

        return ApiResponse::success($this->row($r), 'Cash payout found');
    }

    public function pay(Request $request, WasteBankRedemption $redemption): JsonResponse
    {
        $data = $request->validate(['cash_code' => ['required', 'string', 'regex:/^\d{6}$/']], ['cash_code.regex' => 'Enter the 6-digit code the resident shows.']);
        $r = $this->redemptions->payCash($redemption, $request->user(), $data['cash_code']);

        return ApiResponse::success($this->row($r->load(['center:id,name', 'bank.user:id,name'])), 'Cash payout recorded');
    }

    /** @return array<string, mixed> */
    private function row(WasteBankRedemption $r): array
    {
        return [
            'id' => $r->id, 'redemption_code' => $r->redemption_code, 'amount' => (string) $r->amount,
            'resident' => ['name' => $r->bank?->user?->name], 'center' => $r->center ? ['id' => $r->center->id, 'name' => $r->center->name] : null,
            'status' => $r->status->value, 'status_label' => $r->status->label(), 'status_icon' => $r->status->icon(),
            'has_cash_code' => $r->cash_code_hash !== null && $r->cash_code_expires_at?->isFuture(),
            'cash_code_locked' => $r->cash_code_locked_at !== null, 'approved_at' => $r->approved_at?->toIso8601String(), 'paid_at' => $r->paid_at?->toIso8601String(),
        ];
    }
}
