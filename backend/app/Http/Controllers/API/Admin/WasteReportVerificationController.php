<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\EvidenceAssessment;
use App\Http\Controllers\Controller;
use App\Http\Requests\Verification\IndexVerificationQueueRequest;
use App\Http\Requests\Verification\ReviewEvidenceRequest;
use App\Http\Requests\Verification\VerifyWasteReportRequest;
use App\Http\Resources\WasteReportVerificationResource;
use App\Http\Responses\ApiResponse;
use App\Models\WasteReport;
use App\Services\WasteReportVerificationService;
use Illuminate\Http\JsonResponse;

/** /admin/waste-reports/... verification (STEP 09); routes require waste-reports.verify. */
class WasteReportVerificationController extends Controller
{
    public function __construct(private readonly WasteReportVerificationService $verification) {}

    /** The verification queue, with backend search, filters and pagination. */
    public function index(IndexVerificationQueueRequest $request): JsonResponse
    {
        $page = $this->verification->paginateQueue($request->validated());

        return ApiResponse::success(
            $page->getCollection()->map(fn ($r) => (new WasteReportVerificationResource($r))->resolve($request))->values(),
            'Verification queue retrieved successfully',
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

    public function stats(): JsonResponse
    {
        return ApiResponse::success($this->verification->stats(), 'Verification statistics retrieved successfully');
    }

    public function show(WasteReport $wasteReport): JsonResponse
    {
        return $this->detail($wasteReport, 'Report verification details retrieved successfully');
    }

    public function startReview(VerifyWasteReportRequest $request, WasteReport $wasteReport): JsonResponse
    {
        $report = $this->verification->startReview($wasteReport, $request->user(), $request->validated('internal_notes'));

        return $this->detail($report, 'Review started');
    }

    public function approve(VerifyWasteReportRequest $request, WasteReport $wasteReport): JsonResponse
    {
        $report = $this->verification->approve($wasteReport, $request->user(), $request->validated('internal_notes'), $request->validated('reason'));

        return $this->detail($report, 'Report approved. It can now be assigned for cleanup.');
    }

    public function reject(VerifyWasteReportRequest $request, WasteReport $wasteReport): JsonResponse
    {
        $report = $this->verification->reject($wasteReport, $request->user(), (string) $request->validated('reason'), $request->validated('internal_notes'));

        return $this->detail($report, 'Report rejected');
    }

    public function requestEvidence(VerifyWasteReportRequest $request, WasteReport $wasteReport): JsonResponse
    {
        $report = $this->verification->requestEvidence($wasteReport, $request->user(), (string) $request->validated('reason'), $request->validated('internal_notes'));

        return $this->detail($report, 'More evidence requested from the reporter');
    }

    public function reviewEvidence(ReviewEvidenceRequest $request, WasteReport $wasteReport): JsonResponse
    {
        $assessment = EvidenceAssessment::from($request->validated('evidence_status'));
        $report = $this->verification->reviewEvidence($wasteReport, $request->user(), $assessment, $request->validated('internal_notes'));

        return $this->detail($report, "Marked: {$assessment->label()}");
    }

    private function detail(WasteReport $report, string $message): JsonResponse
    {
        return ApiResponse::success(new WasteReportVerificationResource($this->verification->loadDetail($report->refresh())), $message);
    }
}
