<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\StoreRecurringPickupRequest;
use App\Http\Resources\RecurringPickupResource;
use App\Http\Responses\ApiResponse;
use App\Models\RecurringPickupSchedule;
use App\Services\RecurringPickupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** A resident's recurring pickups (STEP 10). DELETE cancels; nothing is removed. */
class RecurringPickupController extends Controller
{
    private const RELATIONS = ['address', 'category', 'item', 'timeSlot'];

    public function __construct(private readonly RecurringPickupService $recurring) {}

    public function index(Request $request): JsonResponse
    {
        $schedules = $request->user()->recurringPickupSchedules()->with(self::RELATIONS)
            ->orderByRaw("FIELD(status, 'active', 'paused', 'ended', 'cancelled')")->latest('id')->get();

        return ApiResponse::success(RecurringPickupResource::collection($schedules)->resolve($request), 'Recurring pickups retrieved successfully');
    }

    public function store(StoreRecurringPickupRequest $request): JsonResponse
    {
        $schedule = $this->recurring->create($request->user(), $request->validated());

        return ApiResponse::success(new RecurringPickupResource($schedule->load(self::RELATIONS)), 'Recurring pickup created', 201);
    }

    public function show(RecurringPickupSchedule $recurringPickup): JsonResponse
    {
        Gate::authorize('view', $recurringPickup);

        return ApiResponse::success(new RecurringPickupResource($recurringPickup->load([...self::RELATIONS, 'generations'])), 'Recurring pickup retrieved successfully');
    }

    public function update(StoreRecurringPickupRequest $request, RecurringPickupSchedule $recurringPickup): JsonResponse
    {
        Gate::authorize('update', $recurringPickup);
        $schedule = $this->recurring->update($recurringPickup, $request->user(), $request->validated());

        return ApiResponse::success(new RecurringPickupResource($schedule->load(self::RELATIONS)), 'Recurring pickup updated');
    }

    public function pause(RecurringPickupSchedule $recurringPickup): JsonResponse
    {
        Gate::authorize('update', $recurringPickup);

        return ApiResponse::success(new RecurringPickupResource($this->recurring->pause($recurringPickup)->load(self::RELATIONS)), 'Recurring pickup paused');
    }

    public function resume(RecurringPickupSchedule $recurringPickup): JsonResponse
    {
        Gate::authorize('update', $recurringPickup);

        return ApiResponse::success(new RecurringPickupResource($this->recurring->resume($recurringPickup)->load(self::RELATIONS)), 'Recurring pickup resumed');
    }

    public function destroy(RecurringPickupSchedule $recurringPickup): JsonResponse
    {
        Gate::authorize('delete', $recurringPickup);

        return ApiResponse::success(new RecurringPickupResource($this->recurring->cancel($recurringPickup)->load(self::RELATIONS)), 'Recurring pickup cancelled');
    }
}
