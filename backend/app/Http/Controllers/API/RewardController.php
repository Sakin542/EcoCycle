<?php

namespace App\Http\Controllers\API;

use App\Enums\LedgerDirection;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Reward;
use App\Services\UserImpactService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The signed-in user's points: balance, level, where they came from and the ledger.
 * Read-only; redeeming points comes with the full rewards module (STEP 31).
 */
class RewardController extends Controller
{
    public function __construct(private readonly UserImpactService $impact) {}

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'direction' => ['nullable', Rule::enum(LedgerDirection::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $user = $request->user();
        $page = $this->impact->ledger($user, $v['direction'] ?? null, $v['per_page'] ?? 15);

        return ApiResponse::success(
            $this->impact->rewards($user) + ['entries' => $page->getCollection()->map(fn (Reward $r) => [
                'id' => $r->id,
                'points' => $r->points,
                'direction' => $r->transaction_type?->value,
                'type' => $r->reward_type?->value,
                'type_label' => $r->reward_type?->label(),
                'description' => $r->description,
                'status' => $r->status?->value,
                'awarded_at' => $r->awarded_at?->toIso8601String(),
            ])->values()],
            'Rewards retrieved successfully',
            meta: ['pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]],
        );
    }
}
