<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\SmartBinStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\SmartBin\IndexSmartBinsRequest;
use App\Http\Requests\SmartBin\SmartBinRequest;
use App\Http\Resources\SmartBinResource;
use App\Http\Responses\ApiResponse;
use App\Models\SmartBin;
use App\Services\SmartBins\SmartBinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /admin/smart-bins (STEP 14): registration, details, status, archive, lists and map. Needs smart-bins.manage. */
class SmartBinController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly SmartBinService $bins) {}

    public function index(IndexSmartBinsRequest $request): JsonResponse
    {
        return $this->paginated($this->bins->paginate($request->validated()), $request,
            fn ($b) => (new SmartBinResource($b))->resolve($request), 'Smart bins retrieved successfully');
    }

    public function summary(): JsonResponse
    {
        return ApiResponse::success($this->bins->summary(), 'Smart bin summary retrieved successfully');
    }

    /** Every matching bin (same filters as the list), for the map view. */
    public function map(IndexSmartBinsRequest $request): JsonResponse
    {
        return ApiResponse::success($this->bins->forMap($request->validated())->map(fn ($b) => (new SmartBinResource($b))->resolve($request))->values(), 'Smart bin map retrieved successfully');
    }

    /** The 20 m warning while picking a place on the map (never blocks). */
    public function nearbyCheck(Request $request): JsonResponse
    {
        $v = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'ignore_id' => ['nullable', 'integer'],
        ]);

        return ApiResponse::success(['warnings' => $this->bins->nearbyWarnings((float) $v['latitude'], (float) $v['longitude'], $v['ignore_id'] ?? null)], 'Nearby bins checked');
    }

    public function store(SmartBinRequest $request): JsonResponse
    {
        ['bin' => $bin, 'warnings' => $warnings] = $this->bins->create($request->user(), $request->safe()->except(['photo', 'remove_photo']), $request->file('photo'));

        return ApiResponse::success($this->present($bin, $request), 'Smart bin registered', 201, $warnings ? ['warnings' => $warnings] : null);
    }

    public function show(Request $request, SmartBin $smartBin): JsonResponse
    {
        return ApiResponse::success($this->present($smartBin, $request), 'Smart bin retrieved successfully');
    }

    public function update(SmartBinRequest $request, SmartBin $smartBin): JsonResponse
    {
        ['bin' => $bin, 'warnings' => $warnings] = $this->bins->update($smartBin, $request->safe()->except(['photo', 'remove_photo']), $request->file('photo'), $request->boolean('remove_photo'));

        return ApiResponse::success($this->present($bin, $request), 'Smart bin updated', 200, $warnings ? ['warnings' => $warnings] : null);
    }

    public function status(Request $request, SmartBin $smartBin): JsonResponse
    {
        $v = $request->validate(['status' => ['required', Rule::enum(SmartBinStatus::class)]]);
        $bin = $this->bins->setStatus($smartBin, SmartBinStatus::from($v['status']));

        return ApiResponse::success($this->present($bin, $request), "Bin is now {$bin->status->label()}");
    }

    public function archive(Request $request, SmartBin $smartBin): JsonResponse
    {
        $bin = $this->bins->archive($smartBin);

        return ApiResponse::success($this->present($bin, $request), 'Smart bin archived');
    }

    public function restore(Request $request, SmartBin $smartBin): JsonResponse
    {
        return ApiResponse::success($this->present($this->bins->restore($smartBin), $request), 'Smart bin restored');
    }

    /** @return array<string, mixed> */
    private function present(SmartBin $bin, Request $request): array
    {
        $bin->load(['category', 'openOverflow', 'creator'])->loadCount(['problemReports as open_problems_count' => fn ($q) => $q->whereIn('status', ['open', 'in_progress'])]);

        return (new SmartBinResource($bin))->resolve($request);
    }
}
