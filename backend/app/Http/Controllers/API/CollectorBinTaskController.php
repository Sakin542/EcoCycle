<?php

namespace App\Http\Controllers\API;

use App\Enums\BinTaskStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\BinAlert\CompleteBinTaskRequest;
use App\Http\Resources\BinTaskResource;
use App\Http\Responses\ApiResponse;
use App\Models\Collector;
use App\Models\SmartBinCollectionTask;
use App\Services\SmartBins\Alerts\BinTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /collector/bin-tasks (STEP 16), needs smart-bins.update-level: only the collector's OWN tasks
 * (anything else answers 404). Start, complete (photo, optional weight) or fail (reason).
 */
class CollectorBinTaskController extends Controller
{
    private const WITH = ['smartBin.category', 'smartBin.openOverflow', 'vehicle', 'timeSlot', 'routeStop.route', 'alert'];

    public function __construct(private readonly BinTaskService $tasks) {}

    public function index(Request $request): JsonResponse
    {
        $collector = $this->collector($request);
        $v = $request->validate(['status' => ['nullable', 'in:active,done']]);
        $rows = ! $collector ? collect() : SmartBinCollectionTask::query()->with(self::WITH)->where('collector_id', $collector->id)
            ->when(($v['status'] ?? 'active') === 'active',
                fn ($q) => $q->whereIn('status', [BinTaskStatus::Planned->value, BinTaskStatus::InProgress->value]),
                fn ($q) => $q->whereIn('status', [BinTaskStatus::Completed->value, BinTaskStatus::Failed->value])->where('updated_at', '>=', now()->subDays(14)))
            ->orderByRaw("FIELD(priority, 'urgent', 'high', 'normal')")->orderBy('due_at')->limit(100)->get();

        return ApiResponse::success($rows->map(fn ($t) => (new BinTaskResource($t))->forCollector()->resolve($request))->values(), 'Your bin tasks retrieved successfully');
    }

    public function start(Request $request, SmartBinCollectionTask $task): JsonResponse
    {
        $this->mine($request, $task);

        return $this->present($request, $this->tasks->start($task, $request->user()), 'Task started');
    }

    public function complete(CompleteBinTaskRequest $request, SmartBinCollectionTask $task): JsonResponse
    {
        $this->mine($request, $task);

        return $this->present($request, $this->tasks->complete($task, $request->user(), $request->validated(), $request->file('photo')), 'Bin emptied. Thank you.');
    }

    public function fail(Request $request, SmartBinCollectionTask $task): JsonResponse
    {
        $this->mine($request, $task);
        $v = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->present($request, $this->tasks->fail($task, $request->user(), $v['reason']), 'Marked as not done');
    }

    private function collector(Request $request): ?Collector
    {
        return Collector::query()->where('user_id', $request->user()->id)->first();
    }

    private function mine(Request $request, SmartBinCollectionTask $task): void
    {
        $collector = $this->collector($request);
        abort_unless($collector && (int) $task->collector_id === (int) $collector->id, 404, 'Task not found.');
    }

    private function present(Request $request, SmartBinCollectionTask $task, string $message): JsonResponse
    {
        return ApiResponse::success((new BinTaskResource($task->refresh()->load(self::WITH)))->forCollector()->resolve($request), $message);
    }
}
