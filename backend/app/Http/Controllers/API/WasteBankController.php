<?php

namespace App\Http\Controllers\API;

use App\Enums\BankTransactionType;
use App\Enums\DepositStatus;
use App\Enums\PermissionSlug;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\WasteBankDeposit;
use App\Services\WasteBank\WasteBankPresenter;
use App\Services\WasteBankService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * /waste-bank (STEP 19), residents with waste-bank.view-own: their own account only. Balance,
 * amount on hold, available, totals, latest entries, history with filters and CSV, deposits and
 * how each was calculated. Another resident's deposit answers 404.
 */
class WasteBankController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly WasteBankService $banks, private readonly WasteBankPresenter $present) {}

    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $bank = $this->banks->accountFor($user)->refresh();
        $latest = $this->present->rows($this->present->query($bank, [])->limit(5)->get());
        $deposits = WasteBankDeposit::query()->where('waste_bank_id', $bank->id)->with(['center:id,name', 'submission:id,submission_code', 'items.category:id,name', 'items.item:id,name'])
            ->latest('id')->limit(5)->get()->map(fn ($d) => $this->present->deposit($d));

        return ApiResponse::success([
            'account' => $this->present->account($bank),
            'points_balance' => $user->rewardPointsBalance(),
            'latest' => $latest,
            'deposits' => $deposits,
            'waiting_deposits' => WasteBankDeposit::query()->where('waste_bank_id', $bank->id)
                ->whereIn('status', [DepositStatus::PendingPrice->value, DepositStatus::PendingReview->value])->count(),
            'can_redeem' => $user->hasPermission(PermissionSlug::WasteBankRedeem) && ! $bank->isFrozen(),
            'redemption_rules' => [
                'min' => (string) config('ecocycle.waste_bank.redemption.min'),
                'max_per_day' => (string) config('ecocycle.waste_bank.redemption.max_per_day'),
                'methods' => ['cash_at_center', 'mobile_wallet', 'bank_transfer'],
            ],
        ], 'Waste bank retrieved successfully');
    }

    public function transactions(Request $request): JsonResponse
    {
        $bank = $this->banks->accountFor($request->user());
        $f = $this->filters($request);
        $page = $this->present->query($bank, $f)->paginate((int) ($f['per_page'] ?? 20));

        return ApiResponse::success($this->present->rows($page->getCollection()), 'Transactions retrieved successfully', meta: ['pagination' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem(),
        ]]);
    }

    public function export(Request $request): Response
    {
        $bank = $this->banks->accountFor($request->user());
        $rows = $this->present->rows($this->present->query($bank, $this->filters($request))->limit(5000)->get());

        return response($this->present->csv($rows), 200, ['Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="waste-bank-'.$bank->account_code.'.csv"']);
    }

    public function deposits(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::enum(DepositStatus::class)], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $bank = $this->banks->accountFor($request->user());
        $page = WasteBankDeposit::query()->where('waste_bank_id', $bank->id)->with(['center:id,name', 'submission:id,submission_code', 'items.category:id,name', 'items.item:id,name'])
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->latest('id')->paginate((int) ($f['per_page'] ?? 20));

        return $this->paginated($page, $request, fn ($d) => $this->present->deposit($d), 'Deposits retrieved successfully');
    }

    public function deposit(Request $request, WasteBankDeposit $deposit): JsonResponse
    {
        abort_unless((int) $deposit->bank?->user_id === (int) $request->user()->id, 404);
        $deposit->load(['center:id,name', 'submission:id,submission_code', 'items.category:id,name', 'items.item:id,name']);

        return ApiResponse::success($this->present->deposit($deposit, true), 'Deposit retrieved successfully');
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return $request->validate([
            'type' => ['nullable', Rule::enum(BankTransactionType::class)],
            'direction' => ['nullable', 'in:credit,debit'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:30'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
    }
}
