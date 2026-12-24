<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\BinProblemSource;
use App\Enums\BinProblemStatus;
use App\Enums\InspectionStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\SmartBin\CompleteInspectionRequest;
use App\Http\Requests\SmartBin\InspectionScheduleRequest;
use App\Http\Requests\SmartBin\MonitoringFilterRequest;
use App\Http\Requests\SmartBin\ReviewBinReportRequest;
use App\Http\Resources\BinEstimateCheckResource;
use App\Http\Resources\BinInspectionResource;
use App\Http\Resources\BinInspectionScheduleResource;
use App\Http\Resources\BinReportResource;
use App\Http\Responses\ApiResponse;
use App\Models\SmartBin;
use App\Models\SmartBinEstimateCheck;
use App\Models\SmartBinInspection;
use App\Models\SmartBinInspectionSchedule;
use App\Models\SmartBinProblemReport;
use App\Services\SmartBins\BinInspectionService;
use App\Services\SmartBins\BinMonitoringService;
use App\Services\SmartBins\BinReportService;
use App\Services\SmartBins\Estimation\FillEstimateService;
use App\Services\SmartBins\SmartBinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /admin/bin-monitoring, /admin/bin-reports, /admin/bin-estimates, /admin/bin-inspection-schedules
 * and /admin/bin-inspections (STEP 15). Needs smart-bins.manage.
 */
class BinMonitoringController extends Controller
{
    use PaginatesResources;

    public function __construct(
        private readonly BinMonitoringService $monitoring,
        private readonly BinReportService $reports,
        private readonly BinInspectionService $inspections,
        private readonly FillEstimateService $estimates,
        private readonly SmartBinService $bins,
    ) {}

    // ---------------------------------------------------------------- dashboard

    /** Cards, "Needs attention" and map points in one call (the dashboard refreshes this). */
    public function overview(MonitoringFilterRequest $request): JsonResponse
    {
        $data = $this->monitoring->overview($request->validated());

        return ApiResponse::success($data + [
            'refresh_seconds' => (int) config('ecocycle.bin_monitoring.refresh_seconds'),
            'limits' => [
                'stale_after_hours' => (int) config('ecocycle.bin_monitoring.stale_after_hours'),
                'expected_full_within_hours' => (int) config('ecocycle.bin_monitoring.expected_full_within_hours'),
            ],
        ], 'Bin monitoring retrieved successfully');
    }

    public function summary(MonitoringFilterRequest $request): JsonResponse
    {
        $d = $this->monitoring->overview($request->validated());

        return ApiResponse::success($d['summary'] + ['refreshed_at' => $d['refreshed_at']], 'Bin monitoring summary retrieved successfully');
    }

    public function attention(MonitoringFilterRequest $request): JsonResponse
    {
        $d = $this->monitoring->overview($request->validated());

        return ApiResponse::success($d['attention'], 'Bins needing attention retrieved successfully', meta: ['refreshed_at' => $d['refreshed_at']]);
    }

    public function map(MonitoringFilterRequest $request): JsonResponse
    {
        $d = $this->monitoring->overview($request->validated());

        return ApiResponse::success($d['bins'], 'Bin monitoring map retrieved successfully', meta: ['refreshed_at' => $d['refreshed_at']]);
    }

    // ---------------------------------------------------------------- resident reports

    /** ?status=waiting|confirmed|rejected|resolved|all (default waiting), type, area, smart_bin_id. */
    public function reports(MonitoringFilterRequest $request): JsonResponse
    {
        $f = $request->validated();
        $query = SmartBinProblemReport::query()->where('source', BinProblemSource::Resident->value)
            ->with(['smartBin.openOverflow', 'reporters.user', 'reporter', 'reviewer'])
            ->when(! empty($f['type']), fn ($q) => $q->where('type', $f['type']))
            ->when(! empty($f['smart_bin_id']), fn ($q) => $q->where('smart_bin_id', $f['smart_bin_id']))
            ->when(! empty($f['area']) || ! empty($f['bin_type']) || ! empty($f['waste_category_id']), fn ($q) => $q->whereIn('smart_bin_id', $this->bins->filtered($f)->select('id')));
        match ($f['status'] ?? 'waiting') {
            'waiting' => $query->where('status', BinProblemStatus::Open->value)->whereNull('review_result'),
            'confirmed' => $query->where('review_result', 'confirmed'),
            'rejected' => $query->where('review_result', 'rejected'),
            'resolved' => $query->where('status', BinProblemStatus::Resolved->value),
            default => null,
        };
        $page = $query->orderByDesc('reporter_count')->orderBy('created_at')->orderBy('id')->paginate((int) ($f['per_page'] ?? 20));

        return $this->paginated($page, $request, fn ($r) => (new BinReportResource($r))->resolve($request), 'Bin reports retrieved successfully');
    }

    public function report(Request $request, SmartBinProblemReport $report): JsonResponse
    {
        return ApiResponse::success((new BinReportResource($report->load(['smartBin.openOverflow', 'reporters.user', 'reporter', 'reviewer'])))->resolve($request), 'Bin report retrieved successfully');
    }

    public function confirm(ReviewBinReportRequest $request, SmartBinProblemReport $report): JsonResponse
    {
        $v = $request->validated();
        $done = $this->reports->confirm($report, $request->user(), isset($v['fill_percentage']) ? (int) $v['fill_percentage'] : null, $v['note'] ?? null);

        return $this->report($request, $done);
    }

    public function reject(ReviewBinReportRequest $request, SmartBinProblemReport $report): JsonResponse
    {
        $v = $request->validated();
        $done = $this->reports->reject($report, $request->user(), $v['note'], isset($v['fill_percentage']) ? (int) $v['fill_percentage'] : null);

        return $this->report($request, $done);
    }

    // ---------------------------------------------------------------- estimates

    /** Current estimates. ?status=estimated|not_enough_data|not_applicable */
    public function estimates(MonitoringFilterRequest $request): JsonResponse
    {
        $f = $request->validated();
        $page = $this->bins->filtered($f)->with(['fillEstimate', 'openOverflow'])
            ->when(in_array($f['status'] ?? null, ['estimated', 'not_enough_data', 'not_applicable'], true),
                fn ($q) => $q->whereHas('fillEstimate', fn ($e) => $e->where('state', $f['status'])))
            ->orderBy('bin_code')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn (SmartBin $b) => [
            'bin' => ['id' => $b->id, 'bin_code' => $b->bin_code, 'name' => $b->name, 'area' => $b->area, 'status' => $b->status?->value],
            'fill_percentage' => $b->last_reading_at ? $b->current_fill_percentage : null,
            'last_reading_at' => $b->last_reading_at?->toIso8601String(),
            'estimate' => $this->estimates->present($b, $b->fillEstimate),
        ], 'Fill estimates retrieved successfully');
    }

    /** Estimates against the next real reading, with a summary of how close they were. */
    public function accuracy(MonitoringFilterRequest $request): JsonResponse
    {
        $f = $request->validated();
        $base = SmartBinEstimateCheck::query()
            ->when(! empty($f['smart_bin_id']), fn ($q) => $q->where('smart_bin_id', $f['smart_bin_id']))
            ->when(! empty($f['area']) || ! empty($f['bin_type']) || ! empty($f['waste_category_id']), fn ($q) => $q->whereIn('smart_bin_id', $this->bins->filtered($f)->select('id')));
        $stats = (clone $base)->selectRaw('COUNT(*) AS checks, AVG(ABS(error)) AS mae, AVG(error) AS bias, SUM(ABS(error) <= 10) AS within_10')->first();
        $byConfidence = (clone $base)->selectRaw('confidence, COUNT(*) AS checks, AVG(ABS(error)) AS mae')->groupBy('confidence')->get()
            ->map(fn ($r) => ['confidence' => $r->confidence?->value, 'checks' => (int) $r->checks, 'mean_absolute_error' => round((float) $r->mae, 1)])->values();
        $page = (clone $base)->with(['smartBin', 'reading'])->orderByDesc('created_at')->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 25));
        $checks = (int) $stats->checks;

        $response = $this->paginated($page, $request, fn ($c) => (new BinEstimateCheckResource($c))->resolve($request), 'Estimate accuracy retrieved successfully');
        $body = $response->getData(true);
        $body['meta']['summary'] = [
            'checks' => $checks,
            'mean_absolute_error' => $checks ? round((float) $stats->mae, 1) : null,
            'bias' => $checks ? round((float) $stats->bias, 1) : null,
            'within_10_points_percent' => $checks ? (int) round(100 * (int) $stats->within_10 / $checks) : null,
            'by_confidence' => $byConfidence,
        ];

        return $response->setData($body);
    }

    // ---------------------------------------------------------------- schedules and inspections

    public function schedules(MonitoringFilterRequest $request): JsonResponse
    {
        $f = $request->validated();
        $page = SmartBinInspectionSchedule::query()->with(['smartBin', 'collector.user'])
            ->whereIn('smart_bin_id', $this->bins->filtered($f)->select('id'))
            ->orderBy('next_due_on')->orderBy('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn ($s) => (new BinInspectionScheduleResource($s))->resolve($request), 'Inspection schedules retrieved successfully');
    }

    /** One schedule for the chosen bins, or every bin in an area and / or of a type. */
    public function storeSchedules(InspectionScheduleRequest $request): JsonResponse
    {
        $v = $request->validated();
        $bins = ! empty($v['smart_bin_ids'])
            ? SmartBin::query()->whereKey($v['smart_bin_ids'])
            : $this->bins->filtered(array_intersect_key($v, ['area' => 1, 'bin_type' => 1]))->where('status', '!=', 'inactive');
        if (empty($v['smart_bin_ids']) && empty($v['area']) && empty($v['bin_type'])) {
            return ApiResponse::error('Choose bins, an area or a type.', 422, ['smart_bin_ids' => ['Choose bins, an area or a type.']]);
        }
        $result = $this->inspections->setSchedules($request->user(), $bins, $v);

        return ApiResponse::success($result, "Inspection schedule set for {$result['bins']} ".($result['bins'] === 1 ? 'bin' : 'bins'));
    }

    public function updateSchedule(InspectionScheduleRequest $request, SmartBinInspectionSchedule $schedule): JsonResponse
    {
        $s = $this->inspections->updateSchedule($schedule, $request->validated());

        return ApiResponse::success((new BinInspectionScheduleResource($s->load(['smartBin', 'collector.user'])))->resolve($request), 'Inspection schedule updated');
    }

    /** ?status=due|overdue|completed|skipped|all (default: due, overdue first). */
    public function inspectionList(MonitoringFilterRequest $request): JsonResponse
    {
        $f = $request->validated();
        $today = $this->inspections->today()->toDateString();
        $query = SmartBinInspection::query()->with(['smartBin', 'schedule.collector.user', 'inspector'])
            ->whereIn('smart_bin_id', $this->bins->filtered($f)->select('id'))
            ->when(! empty($f['smart_bin_id']), fn ($q) => $q->where('smart_bin_id', $f['smart_bin_id']));
        match ($f['status'] ?? 'due') {
            'due' => $query->where('status', InspectionStatus::Due->value)->orderBy('due_on'),
            'overdue' => $query->where('status', InspectionStatus::Due->value)->whereDate('due_on', '<', $today)->orderBy('due_on'),
            'completed', 'skipped' => $query->where('status', $f['status'])->orderByDesc('inspected_at'),
            default => $query->orderByDesc('due_on'),
        };
        $page = $query->orderBy('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn ($i) => (new BinInspectionResource($i))->resolve($request), 'Inspections retrieved successfully');
    }

    public function completeInspection(CompleteInspectionRequest $request, SmartBinInspection $inspection): JsonResponse
    {
        $done = $this->inspections->complete($inspection, $request->user(), $request->validated(), $request->file('photo'));

        return ApiResponse::success((new BinInspectionResource($done->load(['smartBin', 'schedule.collector.user', 'inspector'])))->resolve($request), 'Inspection saved');
    }

    public function skipInspection(Request $request, SmartBinInspection $inspection): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $done = $this->inspections->skip($inspection, $request->user(), $v['reason']);

        return ApiResponse::success((new BinInspectionResource($done->load(['smartBin', 'schedule.collector.user', 'inspector'])))->resolve($request), 'Inspection skipped');
    }

    /** Accept a "needs cleaning" suggestion: schedules a cleaning job (STEP 14 maintenance). */
    public function scheduleCleaning(Request $request, SmartBinInspection $inspection): JsonResponse
    {
        $v = $request->validate([
            'scheduled_for' => ['nullable', 'date'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $done = $this->inspections->scheduleCleaning($inspection, $request->user(), $v);

        return ApiResponse::success((new BinInspectionResource($done->load(['smartBin', 'schedule.collector.user', 'inspector'])))->resolve($request), 'Cleaning job scheduled');
    }
}
