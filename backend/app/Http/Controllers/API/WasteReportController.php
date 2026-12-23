<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Verification\StoreAdditionalEvidenceRequest;
use App\Http\Requests\WasteReport\IndexWasteReportsRequest;
use App\Http\Requests\WasteReport\StoreWasteReportImagesRequest;
use App\Http\Requests\WasteReport\StoreWasteReportRequest;
use App\Http\Requests\WasteReport\UpdateWasteReportRequest;
use App\Http\Resources\WasteReportResource;
use App\Http\Responses\ApiResponse;
use App\Models\WasteReport;
use App\Models\WasteReportImage;
use App\Services\WasteReportService;
use App\Services\WasteReportVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

/** A resident's own waste reports. WasteReportPolicy answers 404 for other people's reports. */
class WasteReportController extends Controller
{
    public function __construct(private readonly WasteReportService $reports) {}

    public function index(IndexWasteReportsRequest $request): JsonResponse
    {
        return ApiResponse::paginated(
            $this->reports->paginateForReporter($request->user(), $request->validated()),
            WasteReportResource::class,
            'Waste reports retrieved successfully',
        );
    }

    /** Counts of the signed-in user's reports by status. */
    public function summary(Request $request): JsonResponse
    {
        return ApiResponse::success($this->reports->summary($request->user()), 'Waste report summary retrieved successfully');
    }

    public function store(StoreWasteReportRequest $request): JsonResponse
    {
        $report = $this->reports->create($request->user(), Arr::except($request->validated(), ['images']), $request->file('images', []));

        return ApiResponse::success(
            new WasteReportResource($this->reports->loadDetail($report, staff: false)),
            "Report {$report->reference_number} submitted. Thank you!",
            201,
        );
    }

    public function show(WasteReport $wasteReport): JsonResponse
    {
        Gate::authorize('view', $wasteReport);

        $resource = new WasteReportResource($this->reports->loadDetail($wasteReport, staff: false));

        return ApiResponse::success($resource, 'Waste report retrieved successfully');
    }

    public function update(UpdateWasteReportRequest $request, WasteReport $wasteReport): JsonResponse
    {
        Gate::authorize('update', $wasteReport);

        $report = $this->reports->updateByReporter($wasteReport, $request->user(), $request->validated());

        return ApiResponse::success(new WasteReportResource($this->reports->loadDetail($report, staff: false)), 'Waste report updated successfully');
    }

    public function destroy(WasteReport $wasteReport): JsonResponse
    {
        Gate::authorize('delete', $wasteReport);

        $this->reports->withdraw($wasteReport);

        return ApiResponse::success(null, 'Waste report withdrawn');
    }

    public function storeImages(StoreWasteReportImagesRequest $request, WasteReport $wasteReport): JsonResponse
    {
        Gate::authorize('update', $wasteReport);

        $report = $this->reports->addImages($wasteReport, $request->file('images', []));

        return ApiResponse::success(new WasteReportResource($this->reports->loadDetail($report, staff: false)), 'Photos added', 201);
    }

    /** STEP 09: reply to a request for more evidence with extra photos and/or information. Nothing is removed. */
    public function additionalEvidence(StoreAdditionalEvidenceRequest $request, WasteReport $wasteReport, WasteReportVerificationService $verification): JsonResponse
    {
        Gate::authorize('update', $wasteReport);

        $report = $verification->submitAdditionalEvidence($wasteReport, $request->user(), $request->validated('information'), $request->file('images', []));

        return ApiResponse::success(new WasteReportResource($this->reports->loadDetail($report, staff: false)), 'Thank you. Your extra evidence was sent to our team.', 201);
    }

    public function destroyImage(WasteReport $wasteReport, WasteReportImage $image): JsonResponse
    {
        Gate::authorize('update', $wasteReport);

        $this->reports->removeImage($wasteReport, $image);

        return ApiResponse::success(null, 'Photo removed');
    }
}
