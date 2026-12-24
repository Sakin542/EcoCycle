<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\BinTaskStatus;
use App\Enums\RouteStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\BinAlert\AssignBinTaskRequest;
use App\Http\Requests\BinAlert\StoreBinTaskRequest;
use App\Http\Resources\BinTaskResource;
use App\Http\Responses\ApiResponse;
use App\Models\CollectionRoute;
use App\Models\PickupTimeSlot;
use App\Models\SmartBin;
use App\Models\SmartBinCollectionTask;
use App\Services\CollectionAssignmentService;
use App\Services\SmartBins\Alerts\BinTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** /admin/bin-collection-tasks (STEP 16), needs smart-bins.manage. */
class BinTaskController extends Controller
{
    use PaginatesResources;

    private const WITH = ['smartBin.category', 'smartBin.openOverflow', 'collector.user', 'vehicle', 'timeSlot', 'routeStop.route', 'alert', 'creator', 'approver'];

    public function __construct(
        private readonly BinTaskService $tasks,
        private readonly CollectionAssignmentService $assignments,
    ) {}

    /** ?status=active (default) | pending | approved | planned | in_progress | completed | failed | cancelled | all */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'priority' => ['nullable', 'in:normal,high,urgent'],
            'collector_id' => ['nullable', 'integer', 'min:1'],
            'smart_bin_id' => ['nullable', 'integer', 'min:1'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $status = $f['status'] ?? 'active';
        $page = SmartBinCollectionTask::query()->with(self::WITH)
            ->when($status === 'active', fn ($q) => $q->whereIn('status', BinTaskStatus::activeValues()))
            ->when(! in_array($status, ['active', 'all'], true), fn ($q) => $q->where('status', $status))
            ->when(! empty($f['priority']), fn ($q) => $q->where('priority', $f['priority']))
            ->when(! empty($f['collector_id']), fn ($q) => $q->where('collector_id', $f['collector_id']))
            ->when(! empty($f['smart_bin_id']), fn ($q) => $q->where('smart_bin_id', $f['smart_bin_id']))
            ->when(! empty($f['date']), fn ($q) => $q->whereDate('planned_date', $f['date']))
            ->orderByRaw("FIELD(priority, 'urgent', 'high', 'normal')")->orderBy('due_at')->orderBy('id')
            ->paginate((int) ($f['per_page'] ?? 25));

        $response = $this->paginated($page, $request, fn ($t) => (new BinTaskResource($t))->resolve($request), 'Bin collection tasks retrieved successfully');
        $body = $response->getData(true);
        $body['meta']['mode'] = BinTaskService::mode();
        $body['meta']['mode_label'] = BinTaskService::mode() === 'approve' ? 'Staff approve each automatic task' : 'Automatic tasks are ready to plan at once';
        $body['meta']['counts'] = SmartBinCollectionTask::query()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return $response->setData($body);
    }

    public function show(Request $request, SmartBinCollectionTask $task): JsonResponse
    {
        return $this->present($request, $task, 'Bin collection task retrieved successfully');
    }

    public function store(StoreBinTaskRequest $request): JsonResponse
    {
        $task = $this->tasks->create(SmartBin::query()->findOrFail($request->validated('smart_bin_id')), $request->user(), $request->validated());

        return $this->present($request, $task, 'Collection task created', 201);
    }

    public function approve(Request $request, SmartBinCollectionTask $task): JsonResponse
    {
        return $this->present($request, $this->tasks->approve($task, $request->user()), 'Task approved');
    }

    public function assign(AssignBinTaskRequest $request, SmartBinCollectionTask $task): JsonResponse
    {
        return $this->present($request, $this->tasks->assign($task, $request->user(), $request->validated()), 'Task assigned');
    }

    public function addToRoute(Request $request, SmartBinCollectionTask $task): JsonResponse
    {
        $v = $request->validate(['route_id' => ['required', 'integer', 'min:1']]);

        return $this->present($request, $this->tasks->addToRoute($task, CollectionRoute::query()->findOrFail($v['route_id']), $request->user()), 'Added to the route');
    }

    public function cancel(Request $request, SmartBinCollectionTask $task): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->present($request, $this->tasks->cancel($task, $request->user(), $v['reason']), 'Task cancelled');
    }

    /** Collectors, vehicles, slots and routes (draft or assigned) for a date. */
    public function options(Request $request): JsonResponse
    {
        $v = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'pickup_time_slot_id' => ['nullable', 'integer', 'min:1']]);
        $date = Carbon::parse($v['date'] ?? now(config('ecocycle.collection.timezone'))->toDateString());
        $slot = $v['pickup_time_slot_id'] ?? null;

        return ApiResponse::success([
            'mode' => BinTaskService::mode(),
            'collectors' => $this->assignments->collectorOptions($date, $slot)->map(fn ($row) => [
                'id' => $row['collector']->id, 'name' => $row['collector']->user?->name, 'service_area' => $row['collector']->service_area,
                'day_load' => $row['day_load'], 'available' => $row['available'],
            ])->values(),
            'vehicles' => $this->assignments->vehicleOptions($date, $slot)->map(fn ($row) => [
                'id' => $row['vehicle']->id, 'vehicle_code' => $row['vehicle']->vehicle_code, 'capacity_kg' => (float) $row['vehicle']->capacity,
                'load_kg' => round($this->assignments->vehicleLoadKg($row['vehicle']->id, $date, $slot), 1),
                'available' => $row['available'], 'unavailable_reason' => $row['reason'],
            ])->values(),
            'slots' => PickupTimeSlot::query()->where('is_active', true)->orderBy('sort_order')->get()->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'window' => $s->window()])->values(),
            'routes' => CollectionRoute::query()->whereDate('service_date', $date->toDateString())
                ->whereIn('status', [RouteStatus::Draft->value, RouteStatus::Assigned->value])->with('collector.user')->withCount('stops')
                ->orderBy('id')->get()->map(fn ($r) => [
                    'id' => $r->id, 'route_code' => $r->route_code, 'name' => $r->name, 'status' => $r->status->value,
                    'collector' => $r->collector?->user?->name, 'stops' => $r->stops_count,
                ])->values(),
        ], 'Task planning options retrieved successfully');
    }

    private function present(Request $request, SmartBinCollectionTask $task, string $message, int $status = 200): JsonResponse
    {
        return ApiResponse::success((new BinTaskResource($task->refresh()->load(self::WITH)))->resolve($request), $message, $status);
    }
}
