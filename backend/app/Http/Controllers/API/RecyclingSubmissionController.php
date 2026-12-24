<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recycling\SubmissionRequest;
use App\Http\Requests\Recycling\SuggestCentersRequest;
use App\Http\Resources\RecyclingSubmissionResource;
use App\Http\Responses\ApiResponse;
use App\Models\RecyclingItemPhoto;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Services\Recycling\CenterSuggestionService;
use App\Services\Recycling\GradingGuideService;
use App\Services\Recycling\RecyclingSubmissionService;
use App\Services\Recycling\SubmissionRules;
use App\Services\Recycling\SubmissionStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * /recycling (STEP 18), residents with recycling.submit: their own submissions only (others 404).
 * Materials and guides, center suggestions, submissions (draft → submitted, edit, cancel),
 * photos, statistics and a CSV of their own history.
 */
class RecyclingSubmissionController extends Controller
{
    use PaginatesResources;

    public const WITH = ['center', 'timeSlot', 'address', 'collectionRequest', 'items.category', 'items.item', 'items.originalCategory', 'items.originalItem',
        'items.photos.analysis', 'items.recyclingTransaction'];

    public function __construct(
        private readonly RecyclingSubmissionService $submissions,
        private readonly SubmissionStatsService $stats,
    ) {}

    /** What residents may submit, the materials not accepted here (with safety text) and the grading guides. */
    public function materials(SubmissionRules $rules, GradingGuideService $guides): JsonResponse
    {
        $m = $rules->residentMaterials();

        return ApiResponse::success($m + ['grading_guides' => $guides->forCategories(array_column($m['materials'], 'id')),
            'limits' => ['max_items' => (int) config('ecocycle.recycling.max_items'), 'max_photos_per_item' => (int) config('ecocycle.recycling.max_photos_per_item'),
                'max_days_ahead' => (int) config('ecocycle.recycling.max_days_ahead'), 'max_open' => (int) config('ecocycle.recycling.max_open_per_resident'),
                'expire_after_days' => (int) config('ecocycle.recycling.expire_after_days')]], 'Recyclable materials retrieved successfully');
    }

    public function suggestCenters(SuggestCentersRequest $request, CenterSuggestionService $suggestions): JsonResponse
    {
        return ApiResponse::success($suggestions->suggest($request->user(), $request->validated()), 'Center suggestions retrieved successfully');
    }

    public function index(Request $request): JsonResponse
    {
        $f = $this->filters($request);
        $page = $this->stats->query($f, null, $request->user()->id)->with(self::WITH)->orderByDesc('planned_date')->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 15));

        return $this->paginated($page, $request, fn ($s) => (new RecyclingSubmissionResource($s))->resolve($request), 'Recycling submissions retrieved successfully');
    }

    public function store(SubmissionRequest $request): JsonResponse
    {
        $s = $this->submissions->create($request->user(), $request->validated());

        return $this->present($request, $s, $s->status->value === 'submitted' ? 'Submission sent to the center.' : 'Draft saved.', 201);
    }

    public function show(Request $request, RecyclingSubmission $submission): JsonResponse
    {
        Gate::authorize('own', $submission);

        return $this->present($request, $submission, 'Recycling submission retrieved successfully');
    }

    public function update(SubmissionRequest $request, RecyclingSubmission $submission): JsonResponse
    {
        Gate::authorize('own', $submission);

        return $this->present($request, $this->submissions->update($submission, $request->user(), $request->validated()), 'Submission updated');
    }

    public function submit(Request $request, RecyclingSubmission $submission): JsonResponse
    {
        Gate::authorize('own', $submission);

        return $this->present($request, $this->submissions->submit($submission, $request->user()), 'Submission sent to the center.');
    }

    public function cancel(Request $request, RecyclingSubmission $submission): JsonResponse
    {
        Gate::authorize('own', $submission);
        $v = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        return $this->present($request, $this->submissions->cancel($submission, $request->user(), $v['reason'] ?? null), 'Submission cancelled');
    }

    public function addPhoto(Request $request, RecyclingSubmission $submission, RecyclingSubmissionItem $item): JsonResponse
    {
        Gate::authorize('own', $submission);
        abort_unless((int) $item->recycling_submission_id === $submission->id, 404);
        $request->validate(['photo' => ['required', 'file', 'max:'.(int) config('ecocycle.recycling.max_photo_kb')]]);
        $this->submissions->addPhoto($item, $request->user(), $request->file('photo'), RecyclingItemPhoto::RESIDENT);

        return $this->present($request, $submission, 'Photo added', 201);
    }

    public function deletePhoto(Request $request, RecyclingSubmission $submission, RecyclingItemPhoto $photo): JsonResponse
    {
        Gate::authorize('own', $submission);
        abort_unless((int) $photo->item()->value('recycling_submission_id') === $submission->id && $photo->taken_by === RecyclingItemPhoto::RESIDENT, 404);
        $this->submissions->deletePhoto($photo, $request->user());

        return $this->present($request, $submission, 'Photo removed');
    }

    public function statistics(Request $request): JsonResponse
    {
        return ApiResponse::success($this->stats->summary($this->stats->query($this->filters($request), null, $request->user()->id)), 'Recycling statistics retrieved successfully');
    }

    public function export(Request $request): Response
    {
        $csv = $this->stats->csv($this->stats->query($this->filters($request), null, $request->user()->id));

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="my-recycling.csv"']);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'waste_category_id' => ['nullable', 'integer', 'min:1'], 'recycling_center_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:15'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:50'], 'page' => ['nullable', 'integer', 'min:1'],
        ]);
    }

    private function present(Request $request, RecyclingSubmission $s, string $message, int $status = 200): JsonResponse
    {
        return ApiResponse::success((new RecyclingSubmissionResource($s->refresh()->load([...self::WITH, 'histories'])))->detail()->resolve($request), $message, $status);
    }
}
