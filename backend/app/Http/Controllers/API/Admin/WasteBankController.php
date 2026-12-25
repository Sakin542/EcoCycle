<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\CorrectionStatus;
use App\Enums\DepositStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\WasteBank\AdjustmentRequest;
use App\Http\Requests\WasteBank\ReasonRequest;
use App\Http\Responses\ApiResponse;
use App\Models\WasteBank;
use App\Models\WasteBankAdjustment;
use App\Models\WasteBankCorrection;
use App\Models\WasteBankDeposit;
use App\Models\WasteBankRedemption;
use App\Models\WasteBankTransaction;
use App\Services\WasteBank\AdjustmentService;
use App\Services\WasteBank\DepositService;
use App\Services\WasteBank\WasteBankCheckService;
use App\Services\WasteBank\WasteBankPresenter;
use App\Services\WasteBankService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * /admin/waste-bank (STEP 19), waste-bank.manage: totals, accounts, deposits to review, waiting
 * corrections, adjustments and reversals (second admin above the limit), freezing and the
 * ledger check report. Staff never act on their own account.
 */
class WasteBankController extends Controller
{
    use PaginatesResources;

    private const DEPOSIT_WITH = ['center:id,name', 'submission:id,submission_code', 'items.category:id,name', 'items.item:id,name', 'bank.user:id,name,email'];

    public function __construct(private readonly WasteBankPresenter $present) {}

    public function summary(): JsonResponse
    {
        $sum = fn (string $col) => (string) (WasteBank::query()->sum($col) ?: '0.00');

        return ApiResponse::success([
            'accounts' => WasteBank::query()->count(),
            'frozen_accounts' => WasteBank::query()->whereNotNull('frozen_at')->count(),
            'total_balance' => bcadd($sum('current_balance'), '0', 2),
            'total_held' => bcadd($sum('held_balance'), '0', 2),
            'total_deposited' => bcadd($sum('total_deposited'), '0', 2),
            'total_redeemed' => bcadd($sum('total_redeemed'), '0', 2),
            'deposits_pending_review' => WasteBankDeposit::query()->where('status', DepositStatus::PendingReview->value)->count(),
            'deposits_pending_price' => WasteBankDeposit::query()->where('status', DepositStatus::PendingPrice->value)->count(),
            'corrections_waiting' => WasteBankCorrection::query()->where('status', CorrectionStatus::Waiting->value)->count(),
            'adjustments_pending' => WasteBankAdjustment::query()->where('status', 'pending')->count(),
            'redemptions_open' => Schema::hasTable('waste_bank_redemptions') ? WasteBankRedemption::query()->whereIn('status', ['pending', 'approved'])->count() : 0,
            'deposits_from' => config('ecocycle.waste_bank.deposits_from'),
            'review_above' => (string) config('ecocycle.waste_bank.review_above'),
            'second_approval_above' => (string) config('ecocycle.waste_bank.second_approval_above'),
            'check' => cache()->get(WasteBankCheckService::CACHE_KEY),
        ], 'Waste bank summary retrieved successfully');
    }

    public function accounts(Request $request): JsonResponse
    {
        $f = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'frozen' => ['nullable', 'boolean'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = WasteBank::query()->with('user:id,name,email')
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->where('account_code', 'like', "%{$s}%")
                ->orWhereHas('user', fn ($q) => $q->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%"))))
            ->when(array_key_exists('frozen', $f) && $f['frozen'] !== null, fn ($q) => $f['frozen'] ? $q->whereNotNull('frozen_at') : $q->whereNull('frozen_at'))
            ->orderByDesc('current_balance')->orderBy('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn (WasteBank $b) => $this->present->account($b) + ['user' => ['id' => $b->user?->id, 'name' => $b->user?->name, 'email' => $b->user?->email]],
            'Accounts retrieved successfully');
    }

    public function account(Request $request, WasteBank $bank): JsonResponse
    {
        $bank->load('user:id,name,email');
        $f = $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:30'], 'type' => ['nullable', 'string', 'max:20']]);
        $page = $this->present->query($bank, $f)->paginate(20);

        return ApiResponse::success([
            'account' => $this->present->account($bank) + ['user' => ['id' => $bank->user?->id, 'name' => $bank->user?->name, 'email' => $bank->user?->email],
                'is_own' => (int) $bank->user_id === (int) $request->user()->id],
            'transactions' => $this->present->rows($page->getCollection()),
            'deposits' => WasteBankDeposit::query()->where('waste_bank_id', $bank->id)->with(self::DEPOSIT_WITH)->latest('id')->limit(20)->get()->map(fn ($d) => $this->present->deposit($d)),
        ], 'Account retrieved successfully', meta: ['pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function deposits(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::enum(DepositStatus::class)], 'search' => ['nullable', 'string', 'max:30'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = WasteBankDeposit::query()->with(self::DEPOSIT_WITH)
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where('deposit_code', 'like', '%'.strtoupper($s).'%'))
            ->latest('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn ($d) => $this->present->deposit($d) + ['resident' => ['id' => $d->bank?->user?->id, 'name' => $d->bank?->user?->name]], 'Deposits retrieved successfully');
    }

    public function deposit(WasteBankDeposit $deposit): JsonResponse
    {
        $deposit->load(self::DEPOSIT_WITH);

        return ApiResponse::success($this->present->deposit($deposit, true) + ['resident' => ['id' => $deposit->bank?->user?->id, 'name' => $deposit->bank?->user?->name]], 'Deposit retrieved successfully');
    }

    public function approveDeposit(Request $request, WasteBankDeposit $deposit, DepositService $deposits): JsonResponse
    {
        $d = $deposits->approve($deposit, $request->user());

        return ApiResponse::success($this->present->deposit($d->load(self::DEPOSIT_WITH), true), 'Deposit credited');
    }

    public function rejectDeposit(ReasonRequest $request, WasteBankDeposit $deposit, DepositService $deposits): JsonResponse
    {
        $d = $deposits->reject($deposit, $request->user(), $request->validated('reason'));

        return ApiResponse::success($this->present->deposit($d->load(self::DEPOSIT_WITH), true), 'Deposit rejected');
    }

    public function recalculateDeposit(WasteBankDeposit $deposit, DepositService $deposits): JsonResponse
    {
        $d = $deposits->recalculate($deposit);

        return ApiResponse::success($this->present->deposit($d->load(self::DEPOSIT_WITH), true), $d->status === DepositStatus::PendingPrice ? 'Still no price for every material' : 'Deposit calculated');
    }

    public function corrections(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::enum(CorrectionStatus::class)], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = WasteBankCorrection::query()->with(['deposit.bank.user:id,name'])
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->latest('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn (WasteBankCorrection $c) => $this->present->correction($c) + [
            'resident' => ['id' => $c->deposit?->bank?->user?->id, 'name' => $c->deposit?->bank?->user?->name],
            'available_balance' => $c->deposit?->bank?->available(),
        ], 'Corrections retrieved successfully');
    }

    public function applyCorrection(ReasonRequest $request, WasteBankCorrection $correction, DepositService $deposits): JsonResponse
    {
        return ApiResponse::success($this->present->correction($deposits->applyWaiting($correction, $request->user(), $request->validated('reason'))), 'Correction applied');
    }

    public function dismissCorrection(ReasonRequest $request, WasteBankCorrection $correction, DepositService $deposits): JsonResponse
    {
        return ApiResponse::success($this->present->correction($deposits->dismissWaiting($correction, $request->user(), $request->validated('reason'))), 'Correction dismissed');
    }

    public function adjustments(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', 'in:pending,applied,rejected'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = WasteBankAdjustment::query()->with(['bank.user:id,name', 'requester:id,name', 'decider:id,name'])
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->latest('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn (WasteBankAdjustment $a) => $this->present->adjustment($a) + ['can_decide' => $a->status === 'pending' && (int) $a->requested_by !== (int) $request->user()->id],
            'Adjustments retrieved successfully');
    }

    public function storeAdjustment(AdjustmentRequest $request, WasteBank $bank, AdjustmentService $adjustments): JsonResponse
    {
        $target = $request->validated('transaction_id') ? WasteBankTransaction::query()->where('waste_bank_id', $bank->id)->findOrFail($request->validated('transaction_id')) : null;
        $a = $adjustments->request($request->user(), $bank, $request->validated('kind'), $request->validated('amount'), $request->validated('reason'), $target);

        return ApiResponse::success($this->present->adjustment($a->load(['bank.user', 'requester', 'decider'])),
            $a->status === 'pending' ? 'Saved. A second admin must approve it.' : 'Adjustment applied', 201);
    }

    public function approveAdjustment(Request $request, WasteBankAdjustment $adjustment, AdjustmentService $adjustments): JsonResponse
    {
        return ApiResponse::success($this->present->adjustment($adjustments->approve($adjustment, $request->user())->load(['bank.user', 'requester', 'decider'])), 'Adjustment applied');
    }

    public function rejectAdjustment(ReasonRequest $request, WasteBankAdjustment $adjustment, AdjustmentService $adjustments): JsonResponse
    {
        return ApiResponse::success($this->present->adjustment($adjustments->reject($adjustment, $request->user(), $request->validated('reason'))->load(['bank.user', 'requester', 'decider'])), 'Adjustment rejected');
    }

    public function freeze(ReasonRequest $request, WasteBank $bank, WasteBankService $banks): JsonResponse
    {
        return ApiResponse::success($this->present->account($banks->freeze($bank, $request->user(), $request->validated('reason'))), 'Account frozen');
    }

    public function unfreeze(ReasonRequest $request, WasteBank $bank, WasteBankService $banks): JsonResponse
    {
        return ApiResponse::success($this->present->account($banks->unfreeze($bank, $request->user(), $request->validated('reason'))), 'Account unfrozen');
    }

    public function check(): JsonResponse
    {
        return ApiResponse::success(cache()->get(WasteBankCheckService::CACHE_KEY), 'Last check report');
    }

    public function runCheck(WasteBankCheckService $check): JsonResponse
    {
        return ApiResponse::success($check->run(), 'Check finished');
    }
}
