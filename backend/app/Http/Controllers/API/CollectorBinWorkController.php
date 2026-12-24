<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\SmartBin\CompleteInspectionRequest;
use App\Http\Requests\SmartBin\ReviewBinReportRequest;
use App\Http\Resources\BinInspectionResource;
use App\Http\Resources\BinReportResource;
use App\Http\Resources\SmartBinResource;
use App\Http\Responses\ApiResponse;
use App\Models\Collector;
use App\Models\SmartBinInspection;
use App\Models\SmartBinProblemReport;
use App\Services\SmartBins\BinInspectionService;
use App\Services\SmartBins\BinMonitoringService;
use App\Services\SmartBins\BinReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Collectors (STEP 15, smart-bins.update-level): the "Quick update" list, checking residents'
 * reports at the bin, and their inspections. Residents' names are never shown here.
 */
class CollectorBinWorkController extends Controller
{
    public function __construct(
        private readonly BinMonitoringService $monitoring,
        private readonly BinReportService $reports,
        private readonly BinInspectionService $inspections,
    ) {}

    /** GET /collector/smart-bins/quick?latitude=&longitude=: near me or in my area, oldest update first. */
    public function quick(Request $request): JsonResponse
    {
        [$lat, $lng] = $this->where($request);
        $rows = $this->monitoring->quickUpdate($this->collector($request), $lat, $lng);

        return ApiResponse::success($rows->map(fn ($r) => (new SmartBinResource($r['bin']))->forCollector()->withDistance($r['distance_m'])->resolve($request))->values(), 'Bins to update retrieved successfully');
    }

    /** GET /collector/bin-reports: residents' reports waiting for a check. */
    public function reports(Request $request): JsonResponse
    {
        [$lat, $lng] = $this->where($request);
        $rows = $this->reports->waitingForCollector($lat, $lng);

        return ApiResponse::success($rows->map(fn ($r) => (new BinReportResource($r['report']))->forCollector($r['distance_m'])->resolve($request))->values(), 'Reports retrieved successfully');
    }

    public function confirm(ReviewBinReportRequest $request, SmartBinProblemReport $report): JsonResponse
    {
        $v = $request->validated();
        $report = $this->reports->confirm($report, $request->user(), isset($v['fill_percentage']) ? (int) $v['fill_percentage'] : null, $v['note'] ?? null, $this->num($v, 'latitude'), $this->num($v, 'longitude'));

        return ApiResponse::success($this->present($request, $report), 'Report confirmed');
    }

    public function reject(ReviewBinReportRequest $request, SmartBinProblemReport $report): JsonResponse
    {
        $v = $request->validated();
        $report = $this->reports->reject($report, $request->user(), $v['note'], isset($v['fill_percentage']) ? (int) $v['fill_percentage'] : null, $this->num($v, 'latitude'), $this->num($v, 'longitude'));

        return ApiResponse::success($this->present($request, $report), 'Report marked as not confirmed');
    }

    /** GET /collector/bin-inspections: my due and overdue inspections (and ones without a collector). */
    public function inspections(Request $request): JsonResponse
    {
        $collector = $this->collector($request);
        if (! $collector) {
            return ApiResponse::success([], 'No collector profile');
        }
        $rows = $this->inspections->forCollector($collector)->with(['smartBin', 'schedule'])->orderBy('due_on')->orderBy('id')->limit(200)->get();

        return ApiResponse::success(BinInspectionResource::collection($rows)->resolve($request), 'Inspections retrieved successfully');
    }

    public function complete(CompleteInspectionRequest $request, SmartBinInspection $inspection): JsonResponse
    {
        $this->mine($request, $inspection);
        $done = $this->inspections->complete($inspection, $request->user(), $request->validated(), $request->file('photo'));

        return ApiResponse::success((new BinInspectionResource($done->load(['smartBin', 'schedule'])))->resolve($request), 'Inspection saved');
    }

    public function skip(Request $request, SmartBinInspection $inspection): JsonResponse
    {
        $this->mine($request, $inspection);
        $v = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $done = $this->inspections->skip($inspection, $request->user(), $v['reason']);

        return ApiResponse::success((new BinInspectionResource($done->load(['smartBin', 'schedule'])))->resolve($request), 'Inspection skipped');
    }

    // ---------------------------------------------------------------- helpers

    /** A collector may only act on inspections they can see (others answer 404). */
    private function mine(Request $request, SmartBinInspection $inspection): void
    {
        $collector = $this->collector($request);
        abort_unless($collector && $this->inspections->forCollector($collector)->whereKey($inspection->id)->exists(), 404, 'Inspection not found.');
    }

    private function collector(Request $request): ?Collector
    {
        return Collector::query()->where('user_id', $request->user()->id)->first();
    }

    /** @return array{0: ?float, 1: ?float} */
    private function where(Request $request): array
    {
        $v = $request->validate([
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
        ]);

        return [$this->num($v, 'latitude'), $this->num($v, 'longitude')];
    }

    private function num(array $v, string $key): ?float
    {
        return isset($v[$key]) ? (float) $v[$key] : null;
    }

    private function present(Request $request, SmartBinProblemReport $report): array
    {
        return (new BinReportResource($report->load(['smartBin.openOverflow', 'reporters'])))->forCollector()->resolve($request);
    }
}
