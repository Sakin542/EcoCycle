<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicle\CompleteMaintenanceRequest;
use App\Http\Requests\Vehicle\FuelLogRequest;
use App\Http\Requests\Vehicle\MaintenanceRequest;
use App\Http\Requests\Vehicle\UsageLogRequest;
use App\Http\Requests\Vehicle\VehicleDocumentRequest;
use App\Http\Requests\Vehicle\VoidLogRequest;
use App\Http\Resources\VehicleDocumentResource;
use App\Http\Resources\VehicleFuelLogResource;
use App\Http\Resources\VehicleMaintenanceResource;
use App\Http\Resources\VehicleUsageLogResource;
use App\Http\Responses\ApiResponse;
use App\Models\Collector;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleFuelLog;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleUsageLog;
use App\Services\VehicleDocumentService;
use App\Services\VehicleLogService;
use App\Services\VehicleMaintenanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Documents, maintenance, fuel and trip logs of one vehicle (STEP 12). Nested under /admin/vehicles/{vehicle}. */
class VehicleRecordsController extends Controller
{
    use PaginatesResources;

    public function __construct(
        private readonly VehicleDocumentService $documents,
        private readonly VehicleMaintenanceService $maintenance,
        private readonly VehicleLogService $logs,
    ) {}

    // -------------------------------------------------------------- documents

    public function documents(Request $request, Vehicle $vehicle): JsonResponse
    {
        $docs = $vehicle->documents()->with('creator')->orderByRaw('archived_at IS NOT NULL')->orderBy('type')->orderByDesc('expires_on')->orderByDesc('id')->get();

        return ApiResponse::success([
            'summary' => $this->documents->summary($vehicle),
            'documents' => VehicleDocumentResource::collection($docs)->resolve($request),
        ], 'Documents retrieved successfully');
    }

    public function storeDocument(VehicleDocumentRequest $request, Vehicle $vehicle): JsonResponse
    {
        $doc = $this->documents->add($vehicle, $request->user(), $request->safe()->except('file'), $request->file('file'));

        return ApiResponse::success(new VehicleDocumentResource($doc), 'Document added', 201);
    }

    /** A renewal is a new document; the old one stays as history. */
    public function renewDocument(VehicleDocumentRequest $request, Vehicle $vehicle, VehicleDocument $document): JsonResponse
    {
        $this->belongs($document->vehicle_id, $vehicle);
        $doc = $this->documents->add($vehicle, $request->user(), $request->safe()->except('file'), $request->file('file'), renews: $document);

        return ApiResponse::success(new VehicleDocumentResource($doc), 'Document renewed', 201);
    }

    public function archiveDocument(Vehicle $vehicle, VehicleDocument $document): JsonResponse
    {
        $this->belongs($document->vehicle_id, $vehicle);

        return ApiResponse::success(new VehicleDocumentResource($this->documents->archive($document)), 'Document archived');
    }

    /** A short-lived link to the private file. */
    public function downloadDocument(Vehicle $vehicle, VehicleDocument $document): JsonResponse
    {
        $this->belongs($document->vehicle_id, $vehicle);
        $url = $this->documents->fileUrl($document);
        abort_if(! $url, 404, 'This document has no file.');

        return ApiResponse::success(['url' => $url, 'expires_in_minutes' => (int) config('ecocycle.vehicles.file_link_minutes'), 'file_name' => $document->file_name], 'Download link created');
    }

    // ------------------------------------------------------------ maintenance

    public function maintenance(Request $request, Vehicle $vehicle): JsonResponse
    {
        $page = $vehicle->maintenanceRecords()->with('creator')
            ->orderByRaw("FIELD(status, 'in_progress', 'scheduled', 'completed', 'cancelled')")->orderByDesc('id')
            ->paginate((int) $request->integer('per_page', 20));

        return $this->paginated($page, $request, fn ($r) => (new VehicleMaintenanceResource($r))->resolve($request), 'Maintenance retrieved successfully');
    }

    public function storeMaintenance(MaintenanceRequest $request, Vehicle $vehicle): JsonResponse
    {
        return ApiResponse::success(new VehicleMaintenanceResource($this->maintenance->create($vehicle, $request->user(), $request->validated())), 'Maintenance scheduled', 201);
    }

    public function startMaintenance(Request $request, Vehicle $vehicle, VehicleMaintenanceRecord $record): JsonResponse
    {
        $this->belongs($record->vehicle_id, $vehicle);
        $request->validate(['confirm' => ['sometimes', 'boolean']]);
        $confirm = $request->boolean('confirm');

        return ApiResponse::success(new VehicleMaintenanceResource($this->maintenance->start($record, $confirm)), 'Maintenance started; the vehicle is in maintenance');
    }

    public function completeMaintenance(CompleteMaintenanceRequest $request, Vehicle $vehicle, VehicleMaintenanceRecord $record): JsonResponse
    {
        $this->belongs($record->vehicle_id, $vehicle);

        return ApiResponse::success(new VehicleMaintenanceResource($this->maintenance->complete($record, $request->validated())), 'Maintenance completed');
    }

    public function cancelMaintenance(Vehicle $vehicle, VehicleMaintenanceRecord $record): JsonResponse
    {
        $this->belongs($record->vehicle_id, $vehicle);

        return ApiResponse::success(new VehicleMaintenanceResource($this->maintenance->cancel($record)), 'Maintenance cancelled');
    }

    // ------------------------------------------------------------------- logs

    public function fuelLogs(Request $request, Vehicle $vehicle): JsonResponse
    {
        $efficiency = $this->logs->efficiency($vehicle);
        $page = $vehicle->fuelLogs()->with('collector.user')->orderByDesc('filled_at')->orderByDesc('id')->paginate((int) $request->integer('per_page', 20));
        $page->getCollection()->each(fn (VehicleFuelLog $l) => $l->kmPerUnit = $efficiency[$l->id] ?? null);

        return $this->paginated($page, $request, fn ($l) => (new VehicleFuelLogResource($l))->resolve($request), 'Fuel logs retrieved successfully');
    }

    public function storeFuel(FuelLogRequest $request, Vehicle $vehicle): JsonResponse
    {
        $log = $this->logs->addFuel($vehicle, $request->user(), $request->safe()->except('receipt'), $request->file('receipt'));

        return ApiResponse::success(new VehicleFuelLogResource($log), 'Fuel log added', 201);
    }

    public function voidFuel(VoidLogRequest $request, Vehicle $vehicle, VehicleFuelLog $log): JsonResponse
    {
        $this->belongs($log->vehicle_id, $vehicle);

        return ApiResponse::success(new VehicleFuelLogResource($this->logs->voidFuel($log, $request->user(), $request->validated('reason'))), 'Fuel log voided');
    }

    public function usageLogs(Request $request, Vehicle $vehicle): JsonResponse
    {
        $page = $vehicle->usageLogs()->with('collector.user')->orderByDesc('started_at')->orderByDesc('id')->paginate((int) $request->integer('per_page', 20));

        return $this->paginated($page, $request, fn ($l) => (new VehicleUsageLogResource($l))->resolve($request), 'Trips retrieved successfully');
    }

    public function storeUsage(UsageLogRequest $request, Vehicle $vehicle): JsonResponse
    {
        $collector = $request->validated('collector_id') ? Collector::find($request->validated('collector_id')) : null;
        $data = $request->safe()->except('collector_id') + ['collector_id' => $collector?->id];
        $log = $this->logs->startUsage($vehicle, $request->user(), $data);

        return ApiResponse::success(new VehicleUsageLogResource($log), $log->ended_at ? 'Trip recorded' : 'Trip started', 201);
    }

    public function endUsage(UsageLogRequest $request, Vehicle $vehicle, VehicleUsageLog $log): JsonResponse
    {
        $this->belongs($log->vehicle_id, $vehicle);

        return ApiResponse::success(new VehicleUsageLogResource($this->logs->endUsage($log, $request->user(), $request->validated())), 'Trip ended');
    }

    public function voidUsage(VoidLogRequest $request, Vehicle $vehicle, VehicleUsageLog $log): JsonResponse
    {
        $this->belongs($log->vehicle_id, $vehicle);

        return ApiResponse::success(new VehicleUsageLogResource($this->logs->voidUsage($log, $request->user(), $request->validated('reason'))), 'Trip voided');
    }

    private function belongs(int $vehicleId, Vehicle $vehicle): void
    {
        abort_if($vehicleId !== $vehicle->id, 404);
    }
}
