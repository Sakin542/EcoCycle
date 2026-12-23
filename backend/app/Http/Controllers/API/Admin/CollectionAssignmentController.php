<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\AssignCollectionRequest;
use App\Http\Resources\CollectionRequestResource;
use App\Http\Responses\ApiResponse;
use App\Models\CollectionRequest;
use App\Models\PickupTimeSlot;
use App\Services\CollectionAssignmentService;
use App\Services\CollectionRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Collector and vehicle assignment (STEP 10); routes require pickups.manage. */
class CollectionAssignmentController extends Controller
{
    public function __construct(
        private readonly CollectionAssignmentService $assignments,
        private readonly CollectionRequestService $requests,
    ) {}

    /** Collectors (with their load on the date and slot), vehicles and slots for the assignment form. */
    public function options(Request $request): JsonResponse
    {
        $v = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'pickup_time_slot_id' => ['nullable', 'integer', 'min:1']]);
        $date = isset($v['date']) ? Carbon::parse($v['date']) : null;

        return ApiResponse::success([
            'collectors' => $this->assignments->collectorOptions($date, $v['pickup_time_slot_id'] ?? null)->map(fn ($row) => [
                'id' => $row['collector']->id,
                'name' => $row['collector']->user?->name,
                'employee_code' => $row['collector']->employee_code,
                'availability' => $row['collector']->availability_status?->value,
                'current_vehicle_id' => $row['collector']->vehicles->first()?->id,
                'day_load' => $row['day_load'],
                'slot_load' => $row['slot_load'],
                'available' => $row['available'],
            ])->values(),
            'vehicles' => $this->assignments->vehicleOptions()->map(fn ($v) => [
                'id' => $v->id,
                'vehicle_code' => $v->vehicle_code,
                'registration_number' => $v->registration_number,
                'vehicle_type' => $v->vehicle_type?->value,
                'capacity' => (float) $v->capacity,
                'status' => $v->current_status?->value,
            ])->values(),
            'slots' => PickupTimeSlot::query()->orderBy('sort_order')->get()->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'window' => $s->window(), 'is_active' => $s->is_active])->values(),
            'limits' => [
                'collector_max_per_slot' => config('ecocycle.collection.collector_max_per_slot'),
                'collector_max_per_day' => config('ecocycle.collection.collector_max_per_day'),
            ],
        ], 'Assignment options retrieved successfully');
    }

    public function assign(AssignCollectionRequest $request, CollectionRequest $collectionRequest): JsonResponse
    {
        $done = $this->assignments->assign($collectionRequest, $request->user(), (int) $request->validated('collector_id'),
            $request->validated('vehicle_id') ? (int) $request->validated('vehicle_id') : null, $request->validated('notes'));

        return ApiResponse::success((new CollectionRequestResource($this->requests->loadDetail($done, staff: true)))->forStaff(), 'Collector assigned');
    }
}
