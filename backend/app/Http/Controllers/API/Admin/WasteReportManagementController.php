<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\PermissionSlug;
use App\Enums\ReportVerificationStatus;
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
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WasteReport;
use App\Models\WasteReportImageAnalysis;
use App\Services\WasteReportService;
use App\Services\WasteReportVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** /admin/waste-reports; routes require waste-reports.manage. */
class WasteReportManagementController extends Controller
{
    public function __construct(
        private readonly WasteReportService $reports,
        private readonly WasteReportVerificationService $verification,
    ) {}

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
        $actor = $request->user();
        [$reason, $note] = [$request->validated('reason'), $request->validated('internal_note')];

        // STEP 09: verifying and rejecting are verification decisions, so they go through
        // WasteReportVerificationService (verification status, history, waste-reports.verify).
        $decision = match (true) {
            $next === WasteReportStatus::UnderReview && $wasteReport->status === WasteReportStatus::Submitted
                && $wasteReport->verification_status === ReportVerificationStatus::Pending => 'start',
            $next === WasteReportStatus::Verified => 'approve',
            $next === WasteReportStatus::Rejected => 'reject',
            default => null,
        };
        abort_if($decision && $decision !== 'start' && ! $actor->hasPermission(PermissionSlug::WasteReportsVerify), 403, 'Verifying or rejecting a report needs the waste-reports.verify permission.');

        $report = match ($decision) {
            'start' => $this->verification->startReview($wasteReport, $actor, $note),
            'approve' => $this->verification->approve($wasteReport, $actor, $note, $reason),
            'reject' => $this->verification->reject($wasteReport, $actor, (string) $reason, $note),
            default => $this->reports->changeStatus($wasteReport, $actor, $next, $reason, $note),
        };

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

    /**
     * Staff correct the AI's category for this report's analysed photos (or clear the
     * correction with category = null). The model's own answer is kept; the correction is
     * shown instead and used when exporting training data. Audited.
     */
    public function aiCorrection(Request $request, WasteReport $wasteReport): JsonResponse
    {
        $data = $request->validate([
            'category' => ['present', 'nullable', 'string', Rule::exists('waste_categories', 'slug')],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $analyses = WasteReportImageAnalysis::query()
            ->whereIn('waste_report_image_id', $wasteReport->images()->pluck('id'))
            ->where('status', WasteReportImageAnalysis::COMPLETED)
            ->get();
        abort_if($analyses->isEmpty(), 422, 'There is no finished AI analysis to correct on this report.');

        DB::transaction(function () use ($analyses, $data, $request) {
            foreach ($analyses as $analysis) {
                $old = $analysis->only(['corrected_category', 'correction_note']);
                $analysis->forceFill([
                    'corrected_category' => $data['category'],
                    'corrected_by' => $data['category'] ? $request->user()->id : null,
                    'corrected_at' => $data['category'] ? now() : null,
                    'correction_note' => $data['category'] ? ($data['note'] ?? null) : null,
                ])->save();
                AuditLog::record($data['category'] ? 'ai_corrected' : 'ai_correction_cleared', $analysis, $old,
                    ['corrected_category' => $data['category'], 'predicted_category' => $analysis->predicted_category, 'correction_note' => $data['note'] ?? null], $request->user());
            }
        });

        return $this->detail($wasteReport, $data['category'] ? 'AI category corrected. This photo will be used to improve the model.' : 'AI correction removed');
    }

    private function detail(WasteReport $report, string $message, int $status = 200): JsonResponse
    {
        $resource = (new WasteReportResource($this->reports->loadDetail($report->refresh(), staff: true)))->forStaff();

        return ApiResponse::success($resource, $message, $status);
    }
}
