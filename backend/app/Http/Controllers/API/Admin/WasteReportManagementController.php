<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\WasteReportPriority;
use App\Enums\WasteReportStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\WasteReport\AssignWasteReportRequest;
use App\Http\Requests\WasteReport\IndexManagedWasteReportsRequest;
use App\Http\Requests\WasteReport\StoreWasteReportNoteRequest;
use App\Http\Requests\WasteReport\UpdateWasteReportPriorityRequest;
use App\Http\Requests\WasteReport\UpdateWasteReportStatusRequest;
use App\Http\Resources\WasteReportResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Models\WasteReport;
use App\Services\WasteReportService;
use Illuminate\Http\JsonResponse;

/** /admin/waste-reports; routes require waste-reports.manage. */
class WasteReportManagementController extends Controller
{
    public function __construct(private readonly WasteReportService $reports) {}

    public function index(IndexManagedWasteReportsRequest $request): JsonResponse
    {
        $page = $this->reports->paginateForStaff($request->validated());

        return ApiResponse::success(
            $page->getCollection()->map(fn ($r) => (new WasteReportResource($r))->forStaff()->resolve($request))->values(),
            'Waste reports retrieved successfully',
            meta: ['pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ]],
        );
    }

    public function summary(): JsonResponse
    {
        return ApiResponse::success($this->reports->summary(), 'Waste report summary retrieved successfully');
    }

    /** Staff who can be assigned reports. */
    public function assignees(): JsonResponse
    {
        return ApiResponse::success(
            $this->reports->assignableStaff()->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->primaryRole()?->slug])->values(),
            'Assignable staff retrieved successfully',
        );
    }

    public function show(WasteReport $wasteReport): JsonResponse
    {
        return $this->detail($wasteReport, 'Waste report retrieved successfully');
    }

    public function status(UpdateWasteReportStatusRequest $request, WasteReport $wasteReport): JsonResponse
    {
        $next = WasteReportStatus::from($request->validated('status'));
        $report = $this->reports->changeStatus($wasteReport, $request->user(), $next, $request->validated('reason'), $request->validated('internal_note'));

        return $this->detail($report, "Report marked {$next->label()}");
    }

    public function priority(UpdateWasteReportPriorityRequest $request, WasteReport $wasteReport): JsonResponse
    {
        $priority = WasteReportPriority::from($request->validated('priority'));
        $report = $this->reports->changePriority($wasteReport, $request->user(), $priority, $request->validated('reason'));

        return $this->detail($report, "Priority set to {$priority->label()}");
    }

    public function assign(AssignWasteReportRequest $request, WasteReport $wasteReport): JsonResponse
    {
        $assignee = User::findOrFail($request->validated('assigned_to'));
        $report = $this->reports->assign($wasteReport, $request->user(), $assignee, $request->validated('note'));

        return $this->detail($report, "Report assigned to {$assignee->name}");
    }

    public function note(StoreWasteReportNoteRequest $request, WasteReport $wasteReport): JsonResponse
    {
        $report = $this->reports->addNote($wasteReport, $request->user(), $request->validated('note'));

        return $this->detail($report, 'Note added', 201);
    }

    private function detail(WasteReport $report, string $message, int $status = 200): JsonResponse
    {
        $resource = (new WasteReportResource($this->reports->loadDetail($report->refresh(), staff: true)))->forStaff();

        return ApiResponse::success($resource, $message, $status);
    }
}
