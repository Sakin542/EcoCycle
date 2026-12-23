<?php

namespace App\Http\Controllers\API;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicle\FuelLogRequest;
use App\Http\Requests\Vehicle\UsageLogRequest;
use App\Http\Resources\VehicleFuelLogResource;
use App\Http\Resources\VehicleResource;
use App\Http\Resources\VehicleUsageLogResource;
use App\Http\Responses\ApiResponse;
use App\Models\Collector;
use App\Models\Vehicle;
use App\Models\VehicleFuelLog;
use App\Models\VehicleUsageLog;
use App\Services\VehicleLogService;
use App\Services\VehicleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /collector/vehicle (STEP 12): the signed-in collector's current vehicle, document state,
 * and their own fuel and trip logs. Nothing about other vehicles; other people's entries
 * return 404. Routes require vehicles.log-usage.
 */
class CollectorVehicleController extends Controller
{
    public const NO_VEHICLE = 'No vehicle is assigned to you right now. Ask a staff member if you need one.';

    public function __construct(private readonly VehicleService $vehicles, private readonly VehicleLogService $logs) {}

    public function show(Request $request): JsonResponse
    {
        [$collector, $vehicle] = $this->mine($request, required: false);
        if (! $vehicle) {
            return ApiResponse::success(['vehicle' => null, 'open_trip' => null, 'message' => self::NO_VEHICLE], self::NO_VEHICLE);
        }
        $open = VehicleUsageLog::query()->valid()->where('vehicle_id', $vehicle->id)->whereNull('ended_at')->latest('started_at')->first();

        return ApiResponse::success([
            'vehicle' => (new VehicleResource($this->vehicles->decorate($vehicle)))->forCollector()->resolve($request),
            'open_trip' => $open ? (new VehicleUsageLogResource($open))->resolve($request) + ['mine' => $open->collector_id === $collector->id] : null,
        ], 'Your vehicle retrieved successfully');
    }

    /** The collector's own entries, newest first. */
    public function logs(Request $request): JsonResponse
    {
        $collector = $this->collector($request);
        $fuel = VehicleFuelLog::query()->where('collector_id', $collector->id)->latest('filled_at')->limit(30)->get();
        $trips = VehicleUsageLog::query()->where('collector_id', $collector->id)->latest('started_at')->limit(30)->get();

        return ApiResponse::success([
            'fuel' => VehicleFuelLogResource::collection($fuel)->resolve($request),
            'trips' => VehicleUsageLogResource::collection($trips)->resolve($request),
        ], 'Your logs retrieved successfully');
    }

    public function storeFuel(FuelLogRequest $request): JsonResponse
    {
        [$collector, $vehicle] = $this->mine($request);
        $log = $this->logs->addFuel($vehicle, $request->user(), $request->safe()->except(['receipt', 'energy_type']), $request->file('receipt'), $collector);

        return ApiResponse::success(new VehicleFuelLogResource($log), 'Fuel log saved', 201);
    }

    public function correctFuel(FuelLogRequest $request, VehicleFuelLog $log): JsonResponse
    {
        $collector = $this->collector($request);
        abort_if($log->collector_id !== $collector->id, 404);

        return ApiResponse::success(new VehicleFuelLogResource($this->logs->correctFuel($log, $request->user(), $request->safe()->except(['receipt', 'energy_type']))), 'Fuel log corrected');
    }

    public function startTrip(UsageLogRequest $request): JsonResponse
    {
        [$collector, $vehicle] = $this->mine($request);
        $data = $request->safe()->only(['started_at', 'start_odometer_km', 'purpose', 'notes']);
        $log = $this->logs->startUsage($vehicle, $request->user(), $data, $collector);

        return ApiResponse::success(new VehicleUsageLogResource($log), 'Trip started', 201);
    }

    public function endTrip(UsageLogRequest $request, VehicleUsageLog $log): JsonResponse
    {
        $collector = $this->collector($request);
        abort_if($log->collector_id !== $collector->id, 404);

        return ApiResponse::success(new VehicleUsageLogResource($this->logs->endUsage($log, $request->user(), $request->safe()->only(['ended_at', 'end_odometer_km', 'notes']), $collector)), 'Trip ended');
    }

    public function correctTrip(UsageLogRequest $request, VehicleUsageLog $log): JsonResponse
    {
        $collector = $this->collector($request);
        abort_if($log->collector_id !== $collector->id, 404);

        return ApiResponse::success(new VehicleUsageLogResource($this->logs->correctUsage($log, $request->user(), $request->safe()->except('collector_id'))), 'Trip corrected');
    }

    private function collector(Request $request): Collector
    {
        return Collector::query()->where('user_id', $request->user()->id)->first()
            ?? throw new ApiException('Your account has no collector profile yet. Ask an administrator to register you as a collector.', 404);
    }

    /** @return array{0: Collector, 1: ?Vehicle} */
    private function mine(Request $request, bool $required = true): array
    {
        $collector = $this->collector($request);
        $vehicle = $collector->currentVehicle();
        if (! $vehicle && $required) {
            throw new ApiException(self::NO_VEHICLE, 404);
        }

        return [$collector, $vehicle];
    }
}
