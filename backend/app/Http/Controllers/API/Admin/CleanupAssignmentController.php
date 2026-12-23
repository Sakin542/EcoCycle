<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cleanup\AssignCleanupRequest;
use App\Http\Requests\Cleanup\IndexCleanupAssignmentsRequest;
use App\Http\Resources\CleanupAssignmentResource;
use App\Http\Responses\ApiResponse;
use App\Models\CleanupAssignment;
use App\Models\User;
use App\Models\WasteReport;
use App\Services\CleanupAssignmentService;
use App\Services\WasteReportImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** /admin/cleanup-assignments (STEP 09); routes require cleanups.manage. */
class CleanupAssignmentController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly CleanupAssignmentService $cleanups) {}

    public function index(IndexCleanupAssignmentsRequest $request): JsonResponse
    {
        return $this->paginated($this->cleanups->paginate($request->validated()), $request,
            fn ($a) => (new CleanupAssignmentResource($a))->resolve($request), 'Cleanup assignments retrieved successfully');
    }

    /** What the assignment form needs: approved reports awaiting cleanup, collectors and vehicles. */
    public function options(Request $request, WasteReportImageService $images): JsonResponse
    {
        $at = $request->validate(['scheduled_at' => ['nullable', 'date']])['scheduled_at'] ?? null;
        $at = $at ? Carbon::parse($at) : null;

        return ApiResponse::success([
            'reports' => $this->cleanups->reportsAwaitingCleanup()->map(fn (WasteReport $r) => [
                'id' => $r->id,
                'reference_number' => $r->reference_number,
                'title' => $r->title,
                'priority' => $r->priority->value,
                'report_type_label' => $r->report_type->label(),
                'category' => $r->category?->name,
                'location_description' => $r->location_description,
                'latitude' => $r->latitude === null ? null : (float) $r->latitude,
                'longitude' => $r->longitude === null ? null : (float) $r->longitude,
                'verified_at' => $r->verified_at?->toIso8601String(),
                'thumbnail_url' => $r->firstImage ? $images->url($r->firstImage) : null,
            ])->values(),
            'collectors' => $this->cleanups->assignableCollectors()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'open_cleanups' => (int) $u->open_cleanups_count,
            ])->values(),
            // STEP 12: with availability (now, or at ?scheduled_at) and the reason when not.
            'vehicles' => $this->cleanups->availableVehicles($at)->map(fn (array $row) => [
                'id' => $row['vehicle']->id,
                'vehicle_code' => $row['vehicle']->vehicle_code,
                'registration_number' => $row['vehicle']->registration_number,
                'vehicle_type' => $row['vehicle']->vehicle_type?->value,
                'capacity' => $row['vehicle']->capacity,
                'status' => $row['vehicle']->current_status?->value,
                'available' => $row['available'],
                'unavailable_reason' => $row['reason'],
                'warnings' => $row['warnings'],
            ])->values(),
        ], 'Cleanup assignment options retrieved successfully');
    }

    public function store(AssignCleanupRequest $request): JsonResponse
    {
        $report = WasteReport::findOrFail($request->validated('waste_report_id'));
        $assignment = $this->cleanups->create($report, $request->user(), $request->validated());

        return ApiResponse::success(new CleanupAssignmentResource($assignment), 'Cleanup assignment created', 201);
    }

    public function show(CleanupAssignment $cleanupAssignment): JsonResponse
    {
        return ApiResponse::success(new CleanupAssignmentResource($this->cleanups->loadDetail($cleanupAssignment)), 'Cleanup assignment retrieved successfully');
    }

    public function assign(AssignCleanupRequest $request, CleanupAssignment $cleanupAssignment): JsonResponse
    {
        $assignment = $this->cleanups->assign($cleanupAssignment, $request->user(), $request->validated());

        return ApiResponse::success(new CleanupAssignmentResource($assignment), "Cleanup assigned to {$assignment->collector?->name}");
    }
}
