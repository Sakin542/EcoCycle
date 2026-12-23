<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\DocumentState;
use App\Enums\VehicleEnergyType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicle\AssignVehicleRequest;
use App\Http\Requests\Vehicle\StoreVehicleRequest;
use App\Http\Resources\VehicleResource;
use App\Http\Responses\ApiResponse;
use App\Models\Collector;
use App\Models\CollectorVehicleAssignment;
use App\Models\PickupTimeSlot;
use App\Models\Vehicle;
use App\Services\CollectionAgentService;
use App\Services\VehicleAvailabilityService;
use App\Services\VehicleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /admin/vehicles (STEP 12). Reads need vehicles.view; changes need vehicles.manage (routes). */
class VehicleController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly VehicleService $vehicles, private readonly CollectionAgentService $agents) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'vehicle_type' => ['nullable', Rule::enum(VehicleType::class)],
            'status' => ['nullable', Rule::enum(VehicleStatus::class)],
            'energy_type' => ['nullable', Rule::enum(VehicleEnergyType::class)],
            'document_state' => ['nullable', Rule::enum(DocumentState::class)],
            'maintenance_due' => ['nullable', 'boolean'],
            'available_on' => ['nullable', 'date_format:Y-m-d'],
            'pickup_time_slot_id' => ['nullable', 'integer', 'exists:pickup_time_slots,id'],
            'archived' => ['nullable', Rule::in(['only', 'with'])],
            'sort' => ['nullable', Rule::in(['vehicle_code', 'registration_number', 'capacity', 'odometer_km', 'created_at'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->paginated($this->vehicles->paginate($f), $request, fn ($v) => (new VehicleResource($v))->resolve($request), 'Vehicles retrieved successfully');
    }

    public function summary(): JsonResponse
    {
        return ApiResponse::success($this->vehicles->summary(), 'Vehicle summary retrieved successfully');
    }

    public function store(StoreVehicleRequest $request): JsonResponse
    {
        $vehicle = $this->vehicles->create($request->safe()->except('photo'), $request->file('photo'));

        return ApiResponse::success(new VehicleResource($this->vehicles->decorate($vehicle)), 'Vehicle registered', 201);
    }

    public function show(Request $request, Vehicle $vehicle): JsonResponse
    {
        $data = (new VehicleResource($this->vehicles->decorate($vehicle)))->resolve($request);
        $data['active_work'] = $this->vehicles->activeWork($vehicle);

        return ApiResponse::success($data, 'Vehicle retrieved successfully');
    }

    public function update(StoreVehicleRequest $request, Vehicle $vehicle): JsonResponse
    {
        $result = $this->vehicles->update($vehicle, $request->safe()->except('photo'), $request->file('photo'));
        $data = (new VehicleResource($this->vehicles->decorate($result['vehicle'])))->resolve($request);

        return ApiResponse::success($data + ['warnings' => $result['warnings']], $result['warnings'] ? 'Vehicle updated. Check the warnings.' : 'Vehicle updated');
    }

    public function status(Request $request, Vehicle $vehicle): JsonResponse
    {
        $status = VehicleStatus::from($request->validate(['status' => ['required', Rule::enum(VehicleStatus::class)]])['status']);

        return ApiResponse::success(new VehicleResource($this->vehicles->decorate($this->vehicles->changeStatus($vehicle, $status))), 'Vehicle status updated');
    }

    public function archive(Vehicle $vehicle): JsonResponse
    {
        $this->vehicles->archive($vehicle);

        return ApiResponse::success(null, "{$vehicle->vehicle_code} archived");
    }

    public function restore(Vehicle $vehicle): JsonResponse
    {
        return ApiResponse::success(new VehicleResource($this->vehicles->decorate($this->vehicles->restore($vehicle))), "{$vehicle->vehicle_code} restored");
    }

    public function retire(Request $request, Vehicle $vehicle): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']])['reason'];

        return ApiResponse::success(new VehicleResource($this->vehicles->decorate($this->vehicles->retire($vehicle, $reason))), "{$vehicle->vehicle_code} retired");
    }

    /** Can the vehicle be used on a date (and slot)? Same answer as the assignment forms. */
    public function availability(Request $request, Vehicle $vehicle, VehicleAvailabilityService $availability): JsonResponse
    {
        $v = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'pickup_time_slot_id' => ['nullable', 'integer', 'exists:pickup_time_slots,id'],
        ]);
        $slot = isset($v['pickup_time_slot_id']) ? PickupTimeSlot::find($v['pickup_time_slot_id']) : null;

        return ApiResponse::success($availability->check($vehicle, $v['date'], $slot), 'Availability checked');
    }

    // ------------------------------------------------------------ assignment

    public function assign(AssignVehicleRequest $request, Vehicle $vehicle): JsonResponse
    {
        $collector = Collector::findOrFail($request->validated('collector_id'));
        $this->agents->handOver($vehicle, $collector, $request->validated('notes'), $request->boolean('confirm'));

        return ApiResponse::success(new VehicleResource($this->vehicles->decorate($vehicle->refresh())), "{$vehicle->vehicle_code} assigned");
    }

    public function release(Request $request, Vehicle $vehicle): JsonResponse
    {
        $notes = $request->validate(['notes' => ['nullable', 'string', 'max:200']])['notes'] ?? null;
        $this->agents->release($vehicle, $notes);

        return ApiResponse::success(new VehicleResource($this->vehicles->decorate($vehicle->refresh())), "{$vehicle->vehicle_code} released");
    }

    public function assignments(Vehicle $vehicle): JsonResponse
    {
        return ApiResponse::success($this->agents->history($vehicle)->map(fn (CollectorVehicleAssignment $a) => [
            'id' => $a->id,
            'collector' => ['id' => $a->collector_id, 'name' => $a->collector?->user?->name, 'employee_code' => $a->collector?->employee_code],
            'assigned_at' => $a->assigned_at?->toIso8601String(),
            'released_at' => $a->released_at?->toIso8601String(),
            'current' => $a->released_at === null,
            'notes' => $a->notes,
        ])->values(), 'Assignment history retrieved successfully');
    }

    /** Verified, active collectors for the assignment form, with their current vehicle. */
    public function collectorOptions(): JsonResponse
    {
        $collectors = Collector::query()->where('verification_status', 'verified')
            ->whereHas('user', fn ($u) => $u->where('status', 'active'))
            ->with(['user', 'vehicleAssignments' => fn ($q) => $q->whereNull('released_at')->with('vehicle')])
            ->get();

        return ApiResponse::success($collectors->map(fn (Collector $c) => [
            'id' => $c->id,
            'name' => $c->user?->name,
            'employee_code' => $c->employee_code,
            'availability' => $c->availability_status?->value,
            'current_vehicle' => $c->vehicleAssignments->first()?->vehicle?->vehicle_code,
        ])->sortBy('name')->values(), 'Collectors retrieved successfully');
    }
}
