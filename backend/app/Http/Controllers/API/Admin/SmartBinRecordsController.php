<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\BinCondition;
use App\Enums\BinProblemStatus;
use App\Enums\BinProblemType;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\SmartBin\BinMaintenanceRequest;
use App\Http\Requests\SmartBin\BinProblemRequest;
use App\Http\Requests\SmartBin\BinReadingRequest;
use App\Http\Resources\SmartBinMaintenanceResource;
use App\Http\Resources\SmartBinOverflowEventResource;
use App\Http\Resources\SmartBinProblemResource;
use App\Http\Resources\SmartBinReadingResource;
use App\Http\Resources\SmartBinResource;
use App\Http\Responses\ApiResponse;
use App\Models\SmartBin;
use App\Models\SmartBinMaintenanceRecord;
use App\Models\SmartBinOverflowEvent;
use App\Models\SmartBinProblemReport;
use App\Models\SmartBinReading;
use App\Services\SmartBins\SmartBinMaintenanceService;
use App\Services\SmartBins\SmartBinProblemService;
use App\Services\SmartBins\SmartBinReadingService;
use App\Support\SafeCsv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * /admin/smart-bins/{bin}/… (STEP 14): fill-level history and CSV, levels and emptied,
 * overflow events, maintenance jobs and problem reports. Needs smart-bins.manage.
 */
class SmartBinRecordsController extends Controller
{
    use PaginatesResources;

    public function __construct(
        private readonly SmartBinReadingService $readings,
        private readonly SmartBinMaintenanceService $maintenance,
        private readonly SmartBinProblemService $problems,
    ) {}

    // ----------------------------------------------------------- readings

    public function readings(Request $request, SmartBin $smartBin): JsonResponse
    {
        $page = $this->readingQuery($request, $smartBin)->with('recorder')->paginate((int) $request->input('per_page', 50));

        return $this->paginated($page, $request, fn ($r) => (new SmartBinReadingResource($r))->resolve($request), 'Fill-level history retrieved successfully');
    }

    /** The same history as CSV (date filter), safe against formula injection. */
    public function export(Request $request, SmartBin $smartBin): StreamedResponse
    {
        $rows = $this->readingQuery($request, $smartBin)->with('recorder')->limit(20000)->get();
        $tz = config('ecocycle.collection.timezone');

        return response()->streamDownload(function () use ($rows, $smartBin, $tz) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
            fputcsv($out, ['Bin code', 'Recorded at (Asia/Dhaka)', 'Fill level %', 'Condition', 'Source', 'Recorded by', 'Note']);
            foreach ($rows as $r) {
                fputcsv($out, SafeCsv::row([
                    $smartBin->bin_code, $r->recorded_at?->setTimezone($tz)->format('Y-m-d H:i'), $r->fill_percentage,
                    BinCondition::fromLevel($r->fill_percentage)->label(), $r->source?->value, $r->recorder?->name ?? 'System', $r->note,
                ]));
            }
            fclose($out);
        }, "{$smartBin->bin_code}-fill-history.csv", ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    public function storeReading(BinReadingRequest $request, SmartBin $smartBin): JsonResponse
    {
        $v = $request->validated();
        $result = $this->readings->record($smartBin, $request->user(), (int) $v['fill_percentage'], isset($v['recorded_at']) ? Carbon::parse($v['recorded_at']) : null, $v['note'] ?? null);

        return $this->afterReading($request, $result);
    }

    public function emptied(Request $request, SmartBin $smartBin): JsonResponse
    {
        $v = $request->validate(['note' => ['nullable', 'string', 'max:255']]);

        return $this->afterReading($request, $this->readings->markEmptied($smartBin, $request->user(), $v['note'] ?? null), 'Bin marked as emptied');
    }

    // ----------------------------------------------------------- overflow

    public function overflowEvents(Request $request, SmartBin $smartBin): JsonResponse
    {
        $list = $smartBin->overflowEvents()->with(['reporter', 'resolver'])->orderByDesc('started_at')->limit(100)->get();

        return ApiResponse::success(SmartBinOverflowEventResource::collection($list)->resolve($request), 'Overflow events retrieved successfully');
    }

    public function resolveOverflow(Request $request, SmartBin $smartBin, SmartBinOverflowEvent $event): JsonResponse
    {
        abort_unless($event->smart_bin_id === $smartBin->id, 404);
        $v = $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $event = $this->readings->resolveOverflow($event, $request->user(), $v['note'] ?? null);

        return ApiResponse::success((new SmartBinOverflowEventResource($event->load(['reporter', 'resolver'])))->resolve($request), 'Overflow resolved');
    }

    // -------------------------------------------------------- maintenance

    public function maintenance(Request $request, SmartBin $smartBin): JsonResponse
    {
        $list = $smartBin->maintenanceRecords()->with(['assignee', 'creator'])->orderByDesc('id')->limit(100)->get();

        return ApiResponse::success(SmartBinMaintenanceResource::collection($list)->resolve($request), 'Maintenance retrieved successfully');
    }

    public function storeMaintenance(BinMaintenanceRequest $request, SmartBin $smartBin): JsonResponse
    {
        $record = $this->maintenance->schedule($smartBin, $request->user(), $request->validated());

        return ApiResponse::success((new SmartBinMaintenanceResource($record->load(['assignee', 'creator'])))->resolve($request), 'Maintenance scheduled', 201);
    }

    public function startMaintenance(Request $request, SmartBin $smartBin, SmartBinMaintenanceRecord $record): JsonResponse
    {
        abort_unless($record->smart_bin_id === $smartBin->id, 404);

        return $this->job($request, $this->maintenance->start($record), 'Maintenance started; the bin is in maintenance');
    }

    public function completeMaintenance(Request $request, SmartBin $smartBin, SmartBinMaintenanceRecord $record): JsonResponse
    {
        abort_unless($record->smart_bin_id === $smartBin->id, 404);
        $v = $request->validate(['cost' => ['nullable', 'numeric', 'min:0', 'max:9999999'], 'notes' => ['nullable', 'string', 'max:2000']]);

        return $this->job($request, $this->maintenance->complete($record, $request->user(), $v), 'Maintenance completed');
    }

    public function cancelMaintenance(Request $request, SmartBin $smartBin, SmartBinMaintenanceRecord $record): JsonResponse
    {
        abort_unless($record->smart_bin_id === $smartBin->id, 404);
        $v = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        return $this->job($request, $this->maintenance->cancel($record, $v['reason'] ?? null), 'Maintenance cancelled');
    }

    // ----------------------------------------------------------- problems

    /** Every bin's reports (filter by status / type), newest first. */
    public function allProblems(Request $request): JsonResponse
    {
        $v = $request->validate([
            'status' => ['nullable', Rule::enum(BinProblemStatus::class)],
            'type' => ['nullable', Rule::enum(BinProblemType::class)],
            'open' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = SmartBinProblemReport::query()->with(['smartBin', 'reporter', 'resolver', 'maintenance'])
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($v['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($request->boolean('open'), fn ($q) => $q->whereIn('status', [BinProblemStatus::Open->value, BinProblemStatus::InProgress->value]))
            ->orderByDesc('id')->paginate((int) ($v['per_page'] ?? 20));

        return $this->paginated($page, $request, fn ($r) => (new SmartBinProblemResource($r))->resolve($request), 'Problem reports retrieved successfully');
    }

    public function problems(Request $request, SmartBin $smartBin): JsonResponse
    {
        $list = $smartBin->problemReports()->with(['reporter', 'resolver', 'maintenance'])->orderByDesc('id')->limit(100)->get();

        return ApiResponse::success(SmartBinProblemResource::collection($list)->resolve($request), 'Problem reports retrieved successfully');
    }

    public function storeProblem(BinProblemRequest $request, SmartBin $smartBin): JsonResponse
    {
        ['report' => $report, 'created' => $created] = $this->problems->report($smartBin, $request->user(), BinProblemType::from($request->validated('type')), $request->validated('description'), $request->file('photo'));

        return ApiResponse::success((new SmartBinProblemResource($report->load(['reporter', 'resolver', 'maintenance'])))->resolve($request) + ['created' => $created],
            $created ? 'Problem reported' : 'This problem is already reported and open', $created ? 201 : 200);
    }

    public function problemStatus(Request $request, SmartBinProblemReport $report): JsonResponse
    {
        $v = $request->validate(['status' => ['required', Rule::enum(BinProblemStatus::class)], 'resolution_note' => ['nullable', 'string', 'max:255']]);
        $report = $this->problems->setStatus($report, $request->user(), BinProblemStatus::from($v['status']), $v['resolution_note'] ?? null);

        return ApiResponse::success((new SmartBinProblemResource($report->load(['smartBin', 'reporter', 'resolver', 'maintenance'])))->resolve($request), 'Problem report updated');
    }

    public function problemToMaintenance(BinMaintenanceRequest $request, SmartBinProblemReport $report): JsonResponse
    {
        $report = $this->problems->toMaintenance($report, $request->user(), $request->validated());

        return ApiResponse::success((new SmartBinProblemResource($report->load(['smartBin', 'reporter', 'resolver', 'maintenance'])))->resolve($request), 'Maintenance job created from the report', 201);
    }

    // ------------------------------------------------------------ helpers

    /** @return Builder<SmartBinReading> */
    private function readingQuery(Request $request, SmartBin $bin): Builder
    {
        $v = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:200']]);
        $tz = config('ecocycle.collection.timezone');
        $appTz = config('app.timezone');

        return $bin->readings()->getQuery()
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('recorded_at', '>=', Carbon::parse($d, $tz)->startOfDay()->setTimezone($appTz)))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('recorded_at', '<=', Carbon::parse($d, $tz)->endOfDay()->setTimezone($appTz)))
            ->orderByDesc('recorded_at')->orderByDesc('id');
    }

    /** @param array{reading: mixed, applied: bool, bin: SmartBin} $result */
    private function afterReading(Request $request, array $result, string $message = 'Fill level saved'): JsonResponse
    {
        $bin = $result['bin']->refresh()->load(['category', 'openOverflow']);

        return ApiResponse::success([
            'bin' => (new SmartBinResource($bin))->resolve($request),
            'reading' => (new SmartBinReadingResource($result['reading']->load('recorder')))->resolve($request),
            'applied' => $result['applied'],
        ], $result['applied'] ? $message : 'Saved in the history only: a newer level was already recorded');
    }

    private function job(Request $request, SmartBinMaintenanceRecord $record, string $message): JsonResponse
    {
        return ApiResponse::success((new SmartBinMaintenanceResource($record->load(['assignee', 'creator'])))->resolve($request), $message);
    }
}
