<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\RedemptionMethod;
use App\Enums\WasteBankRedemptionStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\WasteBank\ReasonRequest;
use App\Http\Responses\ApiResponse;
use App\Models\WasteBankRedemption;
use App\Services\WasteBank\RedemptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * /admin/waste-bank/redemptions (STEP 19), waste-bank.manage: every payout request. Approve,
 * reject, record a wallet / bank transfer that staff sent by hand. Receiver details only on
 * request, one at a time, and every opening is written to the audit log.
 */
class WasteBankRedemptionController extends Controller
{
    use PaginatesResources;

    private const WITH = ['center:id,name', 'bank.user:id,name', 'approver:id,name', 'payer:id,name', 'histories'];

    public function __construct(private readonly RedemptionService $redemptions) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::enum(WasteBankRedemptionStatus::class)], 'method' => ['nullable', Rule::enum(RedemptionMethod::class)],
            'search' => ['nullable', 'string', 'max:30'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = WasteBankRedemption::query()->with(self::WITH)
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['method'] ?? null, fn ($q, $m) => $q->where('method', $m))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where('redemption_code', 'like', '%'.strtoupper($s).'%'))
            ->latest('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn ($r) => $this->redemptions->present($r, true) + ['is_own' => (int) $r->bank?->user_id === (int) $request->user()->id],
            'Payout requests retrieved successfully');
    }

    public function show(Request $request, WasteBankRedemption $redemption): JsonResponse
    {
        return ApiResponse::success($this->redemptions->present($redemption->load(self::WITH), true) + ['is_own' => (int) $redemption->bank?->user_id === (int) $request->user()->id],
            'Payout request retrieved successfully');
    }

    public function receiver(Request $request, WasteBankRedemption $redemption): JsonResponse
    {
        return ApiResponse::success(['receiver' => $this->redemptions->receiverFor($redemption, $request->user())], 'Receiver details (this view was recorded)');
    }

    public function approve(Request $request, WasteBankRedemption $redemption): JsonResponse
    {
        return ApiResponse::success($this->redemptions->present($this->redemptions->approve($redemption, $request->user())->load(self::WITH), true), 'Payout approved');
    }

    public function reject(ReasonRequest $request, WasteBankRedemption $redemption): JsonResponse
    {
        return ApiResponse::success($this->redemptions->present($this->redemptions->reject($redemption, $request->user(), $request->validated('reason'))->load(self::WITH), true), 'Payout rejected');
    }

    public function pay(Request $request, WasteBankRedemption $redemption): JsonResponse
    {
        $data = $request->validate(['reference_number' => ['required', 'string', 'max:100']]);

        return ApiResponse::success($this->redemptions->present($this->redemptions->payTransfer($redemption, $request->user(), $data['reference_number'])->load(self::WITH), true), 'Payout recorded as paid');
    }
}
