<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\IndexCollectionRequestsRequest;
use App\Http\Requests\Collection\ScheduleCollectionRequest;
use App\Http\Requests\Collection\UpdateCollectionStatusRequest;
use App\Http\Resources\CollectionRequestResource;
use App\Http\Responses\ApiResponse;
use App\Models\CollectionRequest;
use App\Services\CollectionRequestService;
use App\Services\CollectionSchedulingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Pickup scheduling for staff (STEP 10); routes require pickups.manage. In the
 * /admin/collections/{id} routes, {id} is the collection request: the booking that one
 * or more collection runs fulfil.
 */
class CollectionSchedulingController extends Controller
{
    use PaginatesResources;

    public function __construct(
        private readonly CollectionRequestService $requests,
        private readonly CollectionSchedulingService $scheduling,
    ) {}

    public function index(IndexCollectionRequestsRequest $request): JsonResponse
    {
        return $this->paginated($this->requests->paginate($request->validated()), $request,
            fn ($r) => (new CollectionRequestResource($r))->forStaff()->resolve($request), 'Collection requests retrieved successfully');
    }

    /** Counts for the dashboard cards. */
    public function stats(): JsonResponse
    {
        $today = $this->scheduling->today()->toDateString();
        $count = fn (array $statuses) => CollectionRequest::query()->whereIn('status', $statuses)->count();
        $holding = CollectionRequestStatus::slotHoldingValues();

        return ApiResponse::success([
            'pending' => $count([CollectionRequestStatus::Pending->value]),
            'approved' => $count([CollectionRequestStatus::Approved->value]),
            'scheduled' => $count([CollectionRequestStatus::Scheduled->value, CollectionRequestStatus::Assigned->value]),
            'unassigned' => $count([CollectionRequestStatus::Scheduled->value]),
            'in_progress' => $count([CollectionRequestStatus::InProgress->value]),
            'today' => CollectionRequest::query()->whereDate('requested_date', $today)->whereIn('status', $holding)->count(),
            'upcoming' => CollectionRequest::query()->whereDate('requested_date', '>', $today)->whereIn('status', $holding)->count(),
            'cancelled' => $count([CollectionRequestStatus::Cancelled->value]),
            'missed' => $count([CollectionRequestStatus::Missed->value]),
            'completed' => $count([CollectionRequestStatus::Completed->value, CollectionRequestStatus::PartiallyCompleted->value]),
            'today_date' => $today,
        ], 'Scheduling statistics retrieved successfully');
    }

    /** Pickups between two dates (at most 62 days) for the calendar, with the same filters as the list. */
    public function calendar(Request $request): JsonResponse
    {
        $v = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', 'string', 'max:25'],
            'collector_id' => ['nullable', 'integer', 'min:1'],
            'vehicle_id' => ['nullable', 'integer', 'min:1'],
            'area' => ['nullable', 'string', 'max:100'],
        ]);
        if (Carbon::parse($v['from'])->diffInDays(Carbon::parse($v['to'])) > 62) {
            return ApiResponse::error('Choose a range of at most 62 days.', 422, ['to' => ['Choose a range of at most 62 days.']]);
        }

        $requests = CollectionRequest::query()
            ->with(['timeSlot', 'address', 'category', 'user', 'latestCollection.collector.user', 'latestCollection.vehicle'])
            ->whereDate('requested_date', '>=', $v['from'])->whereDate('requested_date', '<=', $v['to'])
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s), fn ($q) => $q->whereNotIn('status', [CollectionRequestStatus::Rejected->value]))
            ->when($v['area'] ?? null, fn ($q, $a) => $q->whereHas('address', fn ($ad) => $ad->withTrashed()->where(fn ($w) => $w->where('district', 'like', "%{$a}%")->orWhere('area', 'like', "%{$a}%"))))
            ->when($v['collector_id'] ?? null, fn ($q, $id) => $q->whereHas('collections', fn ($c) => $c->where('collector_id', $id)->whereIn('collection_status', [...CollectionStatus::activeValues(), 'collected', 'partially_collected', 'missed'])))
            ->when($v['vehicle_id'] ?? null, fn ($q, $id) => $q->whereHas('collections', fn ($c) => $c->where('vehicle_id', $id)))
            ->orderBy('requested_date')->orderBy('pickup_time_slot_id')
            ->limit(1000)->get();

        return ApiResponse::success($requests->map(fn (CollectionRequest $r) => [
            'id' => $r->id,
            'request_code' => $r->request_code,
            'date' => $r->requested_date?->toDateString(),
            'slot' => $r->timeSlot ? ['id' => $r->timeSlot->id, 'name' => $r->timeSlot->name, 'start' => substr((string) $r->timeSlot->start_time, 0, 5), 'end' => substr((string) $r->timeSlot->end_time, 0, 5)] : null,
            'status' => $r->status->value,
            'status_label' => $r->status->label(),
            'request_type_label' => $r->request_type?->label(),
            'category' => $r->category?->name,
            'district' => $r->address?->district,
            'resident' => $r->user?->name,
            'collector' => $r->latestCollection?->collector?->user?->name,
            'vehicle' => $r->latestCollection?->vehicle?->vehicle_code,
        ])->values(), 'Calendar retrieved successfully');
    }

    public function show(CollectionRequest $collectionRequest): JsonResponse
    {
        return $this->detail($collectionRequest, 'Collection request retrieved successfully');
    }

    public function approve(UpdateCollectionStatusRequest $request, CollectionRequest $collectionRequest): JsonResponse
    {
        return $this->detail($this->scheduling->approve($collectionRequest, $request->user(), $request->validated('notes')), 'Request approved');
    }

    public function reject(UpdateCollectionStatusRequest $request, CollectionRequest $collectionRequest): JsonResponse
    {
        return $this->detail($this->scheduling->reject($collectionRequest, $request->user(), (string) $request->validated('reason')), 'Request rejected');
    }

    public function schedule(ScheduleCollectionRequest $request, CollectionRequest $collectionRequest): JsonResponse
    {
        $done = $this->scheduling->schedule($collectionRequest, $request->user(), $request->validated('requested_date'),
            $request->validated('pickup_time_slot_id') ? (int) $request->validated('pickup_time_slot_id') : null, $request->validated('reason'));

        return $this->detail($done, 'Pickup scheduled');
    }

    public function reschedule(ScheduleCollectionRequest $request, CollectionRequest $collectionRequest): JsonResponse
    {
        $done = $this->scheduling->reschedule($collectionRequest, $request->user(), (string) $request->validated('requested_date'),
            (int) $request->validated('pickup_time_slot_id'), $request->validated('reason'));

        return $this->detail($done, 'Pickup rescheduled');
    }

    public function status(UpdateCollectionStatusRequest $request, CollectionRequest $collectionRequest): JsonResponse
    {
        $next = CollectionRequestStatus::from($request->validated('status'));
        $done = $this->scheduling->changeStatus($collectionRequest, $request->user(), $next, $request->validated('notes') ?? $request->validated('reason'));

        return $this->detail($done, "Request {$next->label()}");
    }

    private function detail(CollectionRequest $request, string $message): JsonResponse
    {
        return ApiResponse::success((new CollectionRequestResource($this->requests->loadDetail($request->refresh(), staff: true)))->forStaff(), $message);
    }
}
