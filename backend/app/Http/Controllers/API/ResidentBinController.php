<?php

namespace App\Http\Controllers\API;

use App\Enums\BinProblemStatus;
use App\Enums\BinProblemType;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\SmartBin\ResidentBinReportRequest;
use App\Http\Resources\PublicBinResource;
use App\Http\Resources\ResidentBinReportResource;
use App\Http\Responses\ApiResponse;
use App\Models\SmartBin;
use App\Models\SmartBinProblemReporter;
use App\Services\SmartBins\BinReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Residents (STEP 15, smart-bins.report): public bins near them, and their own "bin is full"
 * reports. Public fields only; residents never set a level and never see other reporters.
 */
class ResidentBinController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly BinReportService $reports) {}

    /** GET /bins?latitude=&longitude=&radius_km=&area= */
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'min:0.1', 'max:10'],
            'area' => ['nullable', 'string', 'max:100'],
        ]);
        $rows = $this->reports->publicBins(
            isset($v['latitude']) ? (float) $v['latitude'] : null, isset($v['longitude']) ? (float) $v['longitude'] : null,
            isset($v['radius_km']) ? (float) $v['radius_km'] : null, $v['area'] ?? null,
        );

        return ApiResponse::success($rows->map(fn ($r) => (new PublicBinResource($r['bin']))->withDistance($r['distance_m'])->resolve($request))->values(), 'Bins retrieved successfully');
    }

    public function show(Request $request, SmartBin $smartBin): JsonResponse
    {
        Gate::authorize('viewPublic', $smartBin);
        $smartBin->load(['category', 'openOverflow']);
        $mine = SmartBinProblemReporter::query()->where('user_id', $request->user()->id)->where('smart_bin_id', $smartBin->id)
            ->whereHas('problem', fn ($q) => $q->whereIn('status', [BinProblemStatus::Open->value, BinProblemStatus::InProgress->value]))
            ->pluck('type')->map(fn ($t) => $t instanceof \BackedEnum ? $t->value : $t)->unique()->values();

        return ApiResponse::success((new PublicBinResource($smartBin))->resolve($request) + [
            'my_open_report_types' => $mine,
            'report_types' => collect(BinProblemType::residentTypes())->map(fn ($t) => [
                'value' => $t, 'label' => BinProblemType::from($t)->label(), 'photo_required' => BinProblemType::from($t)->needsResidentPhoto(),
            ])->all(),
        ], 'Bin retrieved successfully');
    }

    /** POST /bins/{bin}/reports (multipart). */
    public function store(ResidentBinReportRequest $request, SmartBin $smartBin): JsonResponse
    {
        Gate::authorize('viewPublic', $smartBin);
        $v = $request->validated();
        $r = $this->reports->report(
            $smartBin, $request->user(), BinProblemType::from($v['type']), $v['note'] ?? null, $request->file('photo'),
            isset($v['latitude']) ? (float) $v['latitude'] : null, isset($v['longitude']) ? (float) $v['longitude'] : null,
        );
        $entry = $r['entry']->load(['smartBin', 'problem']);

        return ApiResponse::success((new ResidentBinReportResource($entry))->resolve($request),
            $r['new_group'] ? 'Thank you. Your report was sent.' : 'Thank you. Others reported this too; your report was added.', 201);
    }

    /** GET /bin-reports: my reports, newest first. */
    public function mine(Request $request): JsonResponse
    {
        $v = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:50'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = $this->reports->mine($request->user())->paginate((int) ($v['per_page'] ?? 20));

        return $this->paginated($page, $request, fn ($e) => (new ResidentBinReportResource($e))->resolve($request), 'Bin reports retrieved successfully');
    }

    /** GET /bin-reports/{entry}: only the resident's own (others answer 404). */
    public function showMine(Request $request, int $entry): JsonResponse
    {
        $e = $this->reports->mine($request->user())->whereKey($entry)->firstOrFail();

        return ApiResponse::success((new ResidentBinReportResource($e))->resolve($request), 'Bin report retrieved successfully');
    }
}
