<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\AssignCollectionRequest;
use App\Http\Requests\Collector\CollectorVerificationRequest;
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
        $v = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'pickup_time_slot_id' => ['nullable', 'integer', 'min:1'],
            'collection_request_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $date = isset($v['date']) ? Carbon::parse($v['date']) : null;
        // STEP 11: leave out the resident who made the request (nobody collects their own).
        $residentId = isset($v['collection_request_id']) ? CollectionRequest::query()->whereKey($v['collection_request_id'])->value('user_id') : null;

        return ApiResponse::success([
            'collectors' => $this->assignments->collectorOptions($date, $v['pickup_time_slot_id'] ?? null, $residentId)->map(fn ($row) => [
                'id' => $row['collector']->id,
                'name' => $row['collector']->user?->name,
                'employee_code' => $row['collector']->employee_code,
                'availability' => $row['collector']->availability_status?->value,
                'current_vehicle_id' => $row['collector']->vehicles->first()?->id,
                'open_pickups' => (int) $row['collector']->open_collections_count,
                'service_area' => $row['collector']->service_area,
                'day_load' => $row['day_load'],
                'slot_load' => $row['slot_load'],
                'available' => $row['available'],
            ])->values(),
            // STEP 12: every usable-looking vehicle, with availability for this date and slot.
            'vehicles' => $this->assignments->vehicleOptions($date, $v['pickup_time_slot_id'] ?? null)->map(fn ($row) => [
                'id' => $row['vehicle']->id,
                'vehicle_code' => $row['vehicle']->vehicle_code,
                'registration_number' => $row['vehicle']->registration_number,
                'vehicle_type' => $row['vehicle']->vehicle_type?->value,
                'capacity' => (float) $row['vehicle']->capacity,
                'status' => $row['vehicle']->current_status?->value,
                'available' => $row['available'],
                'unavailable_reason' => $row['reason'],
                'warnings' => $row['warnings'],
            ])->values(),
            'slots' => PickupTimeSlot::query()->orderBy('sort_order')->get()->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'window' => $s->window(), 'is_active' => $s->is_active])->values(),
            'limits' => [
                'collector_max_per_slot' => config('ecocycle.collection.collector_max_per_slot'),
                'collector_max_per_day' => config('ecocycle.collection.collector_max_per_day'),
            ],
        ], 'Assignment options retrieved successfully');
    }

    /** STEP 11: verify or reject the proof photo of the request's latest collected run. */
    public function verifyProof(CollectorVerificationRequest $request, CollectionRequest $collectionRequest): JsonResponse
    {
        $decision = VerificationStatus::from($request->validated('decision'));
        $this->assignments->verifyProof($collectionRequest, $request->user(), $decision, $request->validated('note'));

        return ApiResponse::success((new CollectionRequestResource($this->requests->loadDetail($collectionRequest->refresh(), staff: true)))->forStaff(),
            $decision === VerificationStatus::Verified ? 'Proof verified' : 'Proof rejected; the collector can send a corrected one');
    }

    public function assign(AssignCollectionRequest $request, CollectionRequest $collectionRequest): JsonResponse
    {
        $done = $this->assignments->assign($collectionRequest, $request->user(), (int) $request->validated('collector_id'),
            $request->validated('vehicle_id') ? (int) $request->validated('vehicle_id') : null, $request->validated('notes'));

        return ApiResponse::success((new CollectionRequestResource($this->requests->loadDetail($done, staff: true)))->forStaff(), 'Collector assigned');
    }
}
