<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\MaterialPriceStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\WasteBank\MaterialPriceRequest;
use App\Http\Requests\WasteBank\PriceImportRequest;
use App\Http\Requests\WasteBank\ReasonRequest;
use App\Http\Responses\ApiResponse;
use App\Models\MaterialPrice;
use App\Services\WasteBank\MaterialPriceService;
use App\Services\WasteBank\WasteBankNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * /admin/material-prices (STEP 19), material-prices.manage: every price, add one, import a CSV
 * (preview, then all lines or none), approve or reject center suggestions, cancel a future price,
 * and draft prices from the waste guide estimates once.
 */
class MaterialPriceController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly MaterialPriceService $prices) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::enum(MaterialPriceStatus::class)],
            'waste_category_id' => ['nullable', 'integer', 'min:1'],
            'recycling_center_id' => ['nullable', 'integer', 'min:1'],
            'grade' => ['nullable', 'in:A,B,C'],
            'current' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $today = $this->prices->today();
        $page = MaterialPrice::query()->with(['category', 'item', 'center', 'creator:id,name', 'approver:id,name'])->withExists('depositItems as used')
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['waste_category_id'] ?? null, fn ($q, $id) => $q->where('waste_category_id', $id))
            ->when($f['recycling_center_id'] ?? null, fn ($q, $id) => $q->where('recycling_center_id', $id))
            ->when($f['grade'] ?? null, fn ($q, $g) => $q->where('grade', $g))
            ->when(! empty($f['current']), fn ($q) => $q->validOn($today))
            ->orderByDesc('starts_on')->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn (MaterialPrice $p) => $this->row($p, $today), 'Material prices retrieved successfully');
    }

    public function suggestions(): JsonResponse
    {
        $today = $this->prices->today();

        return ApiResponse::success($this->prices->waiting()->map(fn (MaterialPrice $p) => $this->row($p, $today))->values(), 'Price suggestions retrieved successfully');
    }

    public function store(MaterialPriceRequest $request): JsonResponse
    {
        $p = $this->prices->create($request->user(), $request->safe()->except('confirm'), $request->boolean('confirm'));

        return ApiResponse::success($this->row($p->load(['category', 'item', 'center']), $this->prices->today()), 'Price saved', 201);
    }

    public function update(MaterialPriceRequest $request, MaterialPrice $price): JsonResponse
    {
        $p = $this->prices->updateSuggestion($price, $request->safe()->except('confirm'));

        return ApiResponse::success($this->row($p->load(['category', 'item', 'center']), $this->prices->today()), 'Price changed');
    }

    public function approve(Request $request, MaterialPrice $price, WasteBankNotifier $notify): JsonResponse
    {
        $request->validate(['confirm' => ['sometimes', 'boolean']]);
        $p = $this->prices->approve($request->user(), $price, $request->boolean('confirm'));
        $notify->priceDecided($p);

        return ApiResponse::success($this->row($p->load(['category', 'item', 'center']), $this->prices->today()), 'Price approved');
    }

    public function reject(ReasonRequest $request, MaterialPrice $price, WasteBankNotifier $notify): JsonResponse
    {
        $p = $this->prices->reject($request->user(), $price, $request->validated('reason'));
        $notify->priceDecided($p);

        return ApiResponse::success($this->row($p->load(['category', 'item', 'center']), $this->prices->today()), 'Price rejected');
    }

    public function cancel(ReasonRequest $request, MaterialPrice $price): JsonResponse
    {
        $p = $this->prices->cancel($request->user(), $price, $request->validated('reason'));

        return ApiResponse::success($this->row($p->load(['category', 'item', 'center']), $this->prices->today()), 'Price cancelled');
    }

    public function import(PriceImportRequest $request): JsonResponse
    {
        $result = $this->prices->import($request->user(), (string) $request->file('file')->get(), $request->boolean('commit'), $request->boolean('confirm'));
        $message = $result['saved'] > 0 ? "{$result['saved']} prices saved" : ($result['errors'] ? 'Fix the lines with errors. Nothing was saved.' : 'Preview ready. Nothing was saved yet.');

        return ApiResponse::success($result, $message, $result['errors'] && $request->boolean('commit') ? 422 : 200);
    }

    public function fromEstimates(Request $request): JsonResponse
    {
        return ApiResponse::success($this->prices->draftsFromEstimates($request->user()), 'Draft prices created from the waste guide. Check and approve them.');
    }

    /** @return array<string, mixed> */
    private function row(MaterialPrice $p, string $today): array
    {
        $used = $p->used ?? $p->wasUsed();

        return $this->prices->present($p) + [
            'is_current' => $p->status === MaterialPriceStatus::Active && $p->starts_on->toDateString() <= $today && (! $p->ends_on || $p->ends_on->toDateString() >= $today),
            'used' => (bool) $used,
            'can_cancel' => $p->status === MaterialPriceStatus::Active && $p->starts_on->toDateString() > $today && ! $used,
            'created_by' => $p->creator ? ['id' => $p->creator->id, 'name' => $p->creator->name] : null,
            'approved_by' => $p->approver ? ['id' => $p->approver->id, 'name' => $p->approver->name] : null,
            'approved_at' => $p->approved_at?->toIso8601String(),
            'created_at' => $p->created_at?->toIso8601String(),
        ];
    }
}
