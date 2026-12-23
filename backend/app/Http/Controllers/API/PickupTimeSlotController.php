<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\AvailabilityRequest;
use App\Http\Resources\PickupTimeSlotResource;
use App\Http\Responses\ApiResponse;
use App\Models\Address;
use App\Models\PickupTimeSlot;
use App\Services\CollectionSchedulingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/** Pickup time slots and their availability on a date (STEP 10). The booking itself checks again. */
class PickupTimeSlotController extends Controller
{
    public function index(): JsonResponse
    {
        return ApiResponse::success(
            PickupTimeSlotResource::collection(PickupTimeSlot::query()->active()->orderBy('sort_order')->orderBy('start_time')->get())->resolve(request()),
            'Pickup time slots retrieved successfully',
        );
    }

    public function availability(AvailabilityRequest $request, CollectionSchedulingService $scheduling): JsonResponse
    {
        $date = Carbon::parse($request->validated('date'), config('ecocycle.collection.timezone'));
        $address = $request->validated('address_id')
            ? Address::query()->where('user_id', $request->user()->id)->find($request->validated('address_id'))
            : null;
        $ignore = $request->validated('ignore_request_id')
            ? $request->user()->collectionRequests()->whereKey($request->validated('ignore_request_id'))->value('id')
            : null;

        return ApiResponse::success([
            'date' => $date->toDateString(),
            'timezone' => config('ecocycle.collection.timezone'),
            'slots' => $scheduling->availability($date, $address, $ignore)->map(fn ($row) => (new PickupTimeSlotResource($row['slot']))->resolve($request) + [
                'booked' => $row['booked'],
                'remaining' => $row['remaining'],
                'available' => $row['available'],
                'reason' => $row['reason'],
            ])->values(),
        ], 'Availability retrieved successfully');
    }
}
