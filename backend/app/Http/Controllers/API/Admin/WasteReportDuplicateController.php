<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\DuplicateReviewStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Verification\ReviewDuplicateReportRequest;
use App\Http\Resources\WasteReportDuplicateResource;
use App\Http\Responses\ApiResponse;
use App\Models\WasteReport;
use App\Models\WasteReportDuplicate;
use App\Services\DuplicateDetectionService;
use Illuminate\Http\JsonResponse;

/** Duplicate suggestions and their review (STEP 09); routes require waste-reports.verify. */
class WasteReportDuplicateController extends Controller
{
    public function __construct(private readonly DuplicateDetectionService $duplicates) {}

    /** Every suggested or reviewed pair involving the report. */
    public function index(WasteReport $wasteReport): JsonResponse
    {
        return ApiResponse::success(
            WasteReportDuplicateResource::collection($this->duplicates->pairsFor($wasteReport))->resolve(request()),
            'Possible duplicates retrieved successfully',
        );
    }

    /** Runs detection now (it also runs when a report is submitted). Suggests only. */
    public function detect(WasteReport $wasteReport): JsonResponse
    {
        $found = $this->duplicates->detect($wasteReport)->count();

        return ApiResponse::success(
            WasteReportDuplicateResource::collection($this->duplicates->pairsFor($wasteReport))->resolve(request()),
            $found ? "{$found} possible duplicate".($found > 1 ? 's' : '').' found. Review them before deciding.' : 'No possible duplicates found',
            meta: ['found' => $found],
        );
    }

    public function show(int $id): JsonResponse
    {
        return ApiResponse::success(new WasteReportDuplicateResource($this->duplicates->find($id)), 'Duplicate pair retrieved successfully');
    }

    public function review(ReviewDuplicateReportRequest $request, int $id): JsonResponse
    {
        $decision = DuplicateReviewStatus::from($request->validated('decision'));
        $pair = $this->duplicates->review(WasteReportDuplicate::findOrFail($id), $request->user(), $decision, $request->validated('review_notes'));

        return ApiResponse::success(new WasteReportDuplicateResource($pair), "Marked: {$decision->label()}");
    }
}
