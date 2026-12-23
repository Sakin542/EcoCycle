<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\PickupTimeSlotRequest;
use App\Http\Resources\PickupTimeSlotResource;
use App\Http\Responses\ApiResponse;
use App\Models\PickupTimeSlot;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * /admin/pickup-time-slots (STEP 10); requires pickups.manage. Slots are switched off
 * (is_active) rather than deleted, because bookings refer to them. Lowering a capacity
 * never cancels existing bookings; it only stops new ones.
 */
class PickupTimeSlotController extends Controller
{
    public function index(): JsonResponse
    {
        return ApiResponse::success(PickupTimeSlotResource::collection(PickupTimeSlot::query()->orderBy('sort_order')->orderBy('start_time')->get())->resolve(request()),
            'Pickup time slots retrieved successfully');
    }

    public function store(PickupTimeSlotRequest $request): JsonResponse
    {
        $slot = PickupTimeSlot::create($request->validated() + ['is_active' => true]);

        return ApiResponse::success(new PickupTimeSlotResource($slot), 'Time slot created', 201);
    }

    public function update(PickupTimeSlotRequest $request, PickupTimeSlot $pickupTimeSlot): JsonResponse
    {
        $data = $request->validated();
        $start = $data['start_time'] ?? substr((string) $pickupTimeSlot->start_time, 0, 5);
        $end = $data['end_time'] ?? substr((string) $pickupTimeSlot->end_time, 0, 5);
        if ($end <= $start) {
            throw ValidationException::withMessages(['end_time' => 'The end time must be after the start time.']);
        }
        $pickupTimeSlot->update($data);

        return ApiResponse::success(new PickupTimeSlotResource($pickupTimeSlot->refresh()), 'Time slot updated');
    }
}
