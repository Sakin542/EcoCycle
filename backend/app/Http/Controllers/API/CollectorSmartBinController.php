<?php

namespace App\Http\Controllers\API;

use App\Enums\BinProblemType;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\SmartBin\BinProblemRequest;
use App\Http\Requests\SmartBin\BinReadingRequest;
use App\Http\Requests\SmartBin\IndexSmartBinsRequest;
use App\Http\Resources\SmartBinProblemResource;
use App\Http\Resources\SmartBinReadingResource;
use App\Http\Resources\SmartBinResource;
use App\Http\Responses\ApiResponse;
use App\Models\SmartBin;
use App\Services\SmartBins\SmartBinProblemService;
use App\Services\SmartBins\SmartBinReadingService;
use App\Services\SmartBins\SmartBinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * /collector/smart-bins (STEP 14), needs smart-bins.update-level: view bins in use, record a
 * level, mark emptied, report a problem. Nothing else. Archived and inactive bins answer 404.
 */
class CollectorSmartBinController extends Controller
{
    use PaginatesResources;

    public function __construct(
        private readonly SmartBinService $bins,
        private readonly SmartBinReadingService $readings,
        private readonly SmartBinProblemService $problems,
    ) {}

    public function index(IndexSmartBinsRequest $request): JsonResponse
    {
        $f = array_diff_key($request->validated(), ['archived' => true]);
        $page = $this->bins->filtered($f, staff: false)->with(['category', 'openOverflow'])
            ->orderByDesc('current_fill_percentage')->orderBy('bin_code')
            ->paginate((int) ($f['per_page'] ?? 30));

        return $this->paginated($page, $request, fn ($b) => (new SmartBinResource($b))->forCollector()->resolve($request), 'Smart bins retrieved successfully');
    }

    /** Bins around the collector, nearest first. */
    public function nearby(Request $request): JsonResponse
    {
        $v = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'min:0.1', 'max:20'],
        ]);
        $rows = $this->bins->nearby((float) $v['latitude'], (float) $v['longitude'], isset($v['radius_km']) ? (float) $v['radius_km'] : null);

        return ApiResponse::success($rows->take(100)->map(fn ($r) => (new SmartBinResource($r['bin']))->forCollector()->withDistance($r['distance_m'])->resolve($request))->values(), 'Nearby bins retrieved successfully');
    }

    public function show(Request $request, SmartBin $smartBin): JsonResponse
    {
        Gate::authorize('view', $smartBin);
        $smartBin->load(['category', 'openOverflow']);
        $recent = $smartBin->readings()->with('recorder')->orderByDesc('recorded_at')->limit(5)->get();

        return ApiResponse::success((new SmartBinResource($smartBin))->forCollector()->resolve($request) + [
            'recent_readings' => SmartBinReadingResource::collection($recent)->resolve($request),
            'open_problems' => SmartBinProblemResource::collection($smartBin->problemReports()->whereIn('status', ['open', 'in_progress'])->get())->resolve($request),
        ], 'Smart bin retrieved successfully');
    }

    public function reading(BinReadingRequest $request, SmartBin $smartBin): JsonResponse
    {
        Gate::authorize('updateLevel', $smartBin);
        $v = $request->validated();
        $result = $this->readings->record($smartBin, $request->user(), (int) $v['fill_percentage'], isset($v['recorded_at']) ? Carbon::parse($v['recorded_at']) : null, $v['note'] ?? null, clientKey: $v['client_key'] ?? null);

        return $this->after($request, $result, ($result['duplicate'] ?? false) ? 'Already saved' : 'Fill level saved');
    }

    public function emptied(Request $request, SmartBin $smartBin): JsonResponse
    {
        Gate::authorize('updateLevel', $smartBin);
        $v = $request->validate(['note' => ['nullable', 'string', 'max:255']]);

        return $this->after($request, $this->readings->markEmptied($smartBin, $request->user(), $v['note'] ?? null), 'Bin marked as emptied');
    }

    public function problem(BinProblemRequest $request, SmartBin $smartBin): JsonResponse
    {
        Gate::authorize('updateLevel', $smartBin);
        ['report' => $report, 'created' => $created] = $this->problems->report($smartBin, $request->user(), BinProblemType::from($request->validated('type')), $request->validated('description'), $request->file('photo'));

        return ApiResponse::success((new SmartBinProblemResource($report->load('reporter')))->resolve($request) + ['created' => $created],
            $created ? 'Problem reported. Thank you.' : 'This problem is already reported and open', $created ? 201 : 200);
    }

    private function after(Request $request, array $result, string $message): JsonResponse
    {
        $bin = $result['bin']->refresh()->load(['category', 'openOverflow', 'fillEstimate', 'openProblems']);

        return ApiResponse::success([
            'bin' => (new SmartBinResource($bin))->forCollector()->resolve($request),
            'reading' => (new SmartBinReadingResource($result['reading']->load('recorder')))->resolve($request),
            'applied' => $result['applied'],
            'duplicate' => $result['duplicate'] ?? false,
        ], $result['applied'] || ($result['duplicate'] ?? false) ? $message : 'Saved in the history only: a newer level was already recorded');
    }
}
