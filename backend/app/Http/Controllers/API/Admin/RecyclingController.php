<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recycling\CorrectItemRequest;
use App\Http\Requests\Recycling\GradingGuideRequest;
use App\Http\Resources\RecyclingSubmissionResource;
use App\Http\Responses\ApiResponse;
use App\Models\MaterialGradingGuide;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Models\WasteCategory;
use App\Services\Recycling\GradingAccuracyService;
use App\Services\Recycling\GradingGuideService;
use App\Services\Recycling\SubmissionReceivingService;
use App\Services\Recycling\SubmissionStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /admin/recycling (STEP 18), recycling-centers.manage: every submission, detail, corrections
 * after completion (with a reason), grading guides, statistics and the AI grading accuracy page.
 */
class RecyclingController extends Controller
{
    use PaginatesResources;

    private const WITH = ['center', 'timeSlot', 'user', 'collectionRequest', 'items.category', 'items.item', 'items.originalCategory', 'items.originalItem',
        'items.photos.analysis', 'items.recyclingTransaction', 'histories.changer'];

    public function __construct(private readonly SubmissionStatsService $stats) {}

    public function index(Request $request): JsonResponse
    {
        $f = $this->filters($request);
        $page = $this->stats->query($f)->with(self::WITH)->orderByDesc('planned_date')->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn ($s) => (new RecyclingSubmissionResource($s))->forStaff()->resolve($request), 'Submissions retrieved successfully');
    }

    public function show(Request $request, RecyclingSubmission $submission): JsonResponse
    {
        return ApiResponse::success((new RecyclingSubmissionResource($submission->load(self::WITH)))->forStaff()->detail()->resolve($request), 'Submission retrieved successfully');
    }

    public function correct(CorrectItemRequest $request, RecyclingSubmissionItem $item, SubmissionReceivingService $receiving): JsonResponse
    {
        $receiving->correct($item, $request->user(), $request->validated());
        $s = RecyclingSubmission::query()->findOrFail($item->recycling_submission_id)->load(self::WITH);

        return ApiResponse::success((new RecyclingSubmissionResource($s))->forStaff()->detail()->resolve($request), 'Correction saved');
    }

    public function statistics(Request $request): JsonResponse|Response
    {
        $f = $this->filters($request) + $request->validate(['format' => ['nullable', 'in:json,csv']]);
        $q = $this->stats->query($f);
        if (($f['format'] ?? 'json') === 'csv') {
            return response($this->stats->csv($q), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="recycling-submissions.csv"']);
        }

        return ApiResponse::success($this->stats->summary($q), 'Recycling statistics retrieved successfully');
    }

    public function accuracy(GradingAccuracyService $accuracy): JsonResponse
    {
        return ApiResponse::success($accuracy->report(), 'Grading accuracy retrieved successfully');
    }

    public function guides(Request $request, GradingGuideService $guides): JsonResponse
    {
        $ids = WasteCategory::query()->pluck('id')->all();

        return ApiResponse::success($guides->forCategories($ids, true), 'Grading guides retrieved successfully');
    }

    public function storeGuide(GradingGuideRequest $request, GradingGuideService $guides): JsonResponse
    {
        $g = $guides->save($request->user(), $request->safe()->except('photo'), $request->file('photo'));

        return ApiResponse::success(['id' => $g->id], 'Grading guide saved', 201);
    }

    public function destroyGuide(MaterialGradingGuide $guide): JsonResponse
    {
        $guide->forceFill(['active' => false])->save();

        return ApiResponse::success(null, 'Grading guide switched off');
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'waste_category_id' => ['nullable', 'integer', 'min:1'],
            'recycling_center_id' => ['nullable', 'integer', 'min:1'], 'status' => ['nullable', 'string', 'max:15'], 'method' => ['nullable', 'in:drop_off,pickup'],
            'search' => ['nullable', 'string', 'max:30'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'],
        ]);
    }
}
