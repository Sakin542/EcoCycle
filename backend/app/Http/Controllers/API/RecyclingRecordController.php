<?php

namespace App\Http\Controllers\API;

use App\Enums\PermissionSlug;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Resources\RecyclingRecordResource;
use App\Models\RecyclingCenter;
use App\Services\RecyclingCenters\RecyclingRecordService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /recycling-records (STEP 17; the address is kept): processing records. Admins and report
 * viewers see every center; a manager sees only their own centers.
 */
class RecyclingRecordController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly RecyclingRecordService $records) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'recycling_center_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:20'],
            'waste_category_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $all = $user->hasPermission(PermissionSlug::RecyclingCentersManage) || $user->hasPermission(PermissionSlug::ReportsView);
        $ids = $all ? null : RecyclingCenter::query()->where('manager_id', $user->id)->pluck('id')->all();
        $page = $this->records->query($f, $ids)->with(['recyclingCenter', 'category', 'collection.collectionRequest', 'receiver'])
            ->orderByDesc('transaction_date')->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn ($t) => (new RecyclingRecordResource($t))->resolve($request), 'Recycling records retrieved successfully');
    }
}
