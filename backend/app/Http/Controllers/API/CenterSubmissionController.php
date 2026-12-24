<?php

namespace App\Http\Controllers\API;

use App\Enums\SubmissionStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recycling\CenterItemsRequest;
use App\Http\Resources\RecyclingSubmissionResource;
use App\Http\Responses\ApiResponse;
use App\Models\RecyclingCenter;
use App\Models\RecyclingItemPhoto;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Services\Recycling\GradingGuideService;
use App\Services\Recycling\RecyclingSubmissionService;
use App\Services\Recycling\SubmissionReceivingService;
use App\Services\Recycling\SubmissionStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * /recycling-center/submissions (STEP 18), for Recycling Center Managers: submissions to their
 * own centers only (others 404). Expected deliveries, find by code, accept or reject, receive,
 * weigh and grade (with photos and the AI hint), complete, statistics.
 */
class CenterSubmissionController extends Controller
{
    use PaginatesResources;

    private const WITH = ['center', 'timeSlot', 'user', 'collectionRequest', 'items.category', 'items.item', 'items.originalCategory', 'items.originalItem',
        'items.photos.analysis', 'items.recyclingTransaction', 'histories.changer'];

    public function __construct(
        private readonly SubmissionReceivingService $receiving,
        private readonly RecyclingSubmissionService $submissions,
        private readonly SubmissionStatsService $stats,
    ) {}

    /** Expected and open submissions: today by default, or a date, a status, a search by code. */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'recycling_center_id' => ['nullable', 'integer', 'min:1'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'string', 'max:15'], 'view' => ['nullable', 'in:expected,open,all'], 'search' => ['nullable', 'string', 'max:30'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'], 'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $ids = $this->centerIds($request);
        $view = $f['view'] ?? 'expected';
        $q = $this->stats->query(['recycling_center_id' => $f['recycling_center_id'] ?? null, 'status' => $f['status'] ?? null, 'search' => $f['search'] ?? null], $ids)
            ->when($view === 'expected', fn ($q) => $q->whereIn('status', [SubmissionStatus::Submitted->value, SubmissionStatus::Accepted->value, SubmissionStatus::Received->value])
                ->whereDate('planned_date', $f['date'] ?? now(config('ecocycle.recycling.timezone'))->toDateString()))
            ->when($view === 'open', fn ($q) => $q->whereIn('status', [SubmissionStatus::Submitted->value, SubmissionStatus::Accepted->value, SubmissionStatus::Received->value]))
            ->when($view === 'all', fn ($q) => $q->where('status', '!=', SubmissionStatus::Draft->value))
            ->with(self::WITH)->orderBy('planned_date')->orderBy('id');
        $page = $q->paginate((int) ($f['per_page'] ?? 25));
        $response = $this->paginated($page, $request, fn ($s) => (new RecyclingSubmissionResource($s))->forStaff()->resolve($request), 'Submissions retrieved successfully');
        $body = $response->getData(true);
        $body['meta']['today'] = $this->stats->today($ids);

        return $response->setData($body);
    }

    public function find(Request $request): JsonResponse
    {
        $v = $request->validate(['code' => ['required', 'string', 'max:30']]);
        $s = $this->receiving->findByCode($this->centerIds($request), $v['code']);

        return $this->present($request, $s, 'Submission found');
    }

    public function show(Request $request, RecyclingSubmission $submission): JsonResponse
    {
        $this->authorizeCenter($submission);

        return $this->present($request, $submission, 'Submission retrieved successfully');
    }

    public function accept(Request $request, RecyclingSubmission $submission): JsonResponse
    {
        $this->authorizeCenter($submission);

        return $this->present($request, $this->receiving->accept($submission, $request->user()), 'Submission accepted');
    }

    public function reject(Request $request, RecyclingSubmission $submission): JsonResponse
    {
        $this->authorizeCenter($submission);
        $v = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->present($request, $this->receiving->reject($submission, $request->user(), $v['reason']), 'Submission rejected');
    }

    public function receive(Request $request, RecyclingSubmission $submission): JsonResponse
    {
        $this->authorizeCenter($submission);

        return $this->present($request, $this->receiving->receive($submission, $request->user()), 'Received at the center');
    }

    public function items(CenterItemsRequest $request, RecyclingSubmission $submission): JsonResponse
    {
        $this->authorizeCenter($submission);

        return $this->present($request, $this->receiving->saveItems($submission, $request->user(), $request->validated('items'), (bool) $request->validated('confirm')), 'Saved');
    }

    public function addPhoto(Request $request, RecyclingSubmission $submission, RecyclingSubmissionItem $item): JsonResponse
    {
        $this->authorizeCenter($submission);
        abort_unless((int) $item->recycling_submission_id === $submission->id, 404);
        $request->validate(['photo' => ['required', 'file', 'max:'.(int) config('ecocycle.recycling.max_photo_kb')]]);
        $this->submissions->addPhoto($item, $request->user(), $request->file('photo'), RecyclingItemPhoto::CENTER);

        return $this->present($request, $submission, 'Photo added', 201);
    }

    public function complete(CenterItemsRequest $request, RecyclingSubmission $submission): JsonResponse
    {
        $this->authorizeCenter($submission);
        $s = $this->receiving->complete($submission, $request->user(), $request->validated('items'), (bool) $request->validated('confirm'));

        return $this->present($request, $s, 'Completed: records saved');
    }

    /** Guides for the materials of this submission, shown beside the grade buttons. */
    public function guides(Request $request, RecyclingSubmission $submission, GradingGuideService $guides): JsonResponse
    {
        $this->authorizeCenter($submission);

        return ApiResponse::success($guides->forCategories($submission->items()->pluck('waste_category_id')->unique()->values()->all()), 'Grading guides retrieved successfully');
    }

    public function statistics(Request $request): JsonResponse|Response
    {
        $f = $request->validate(['recycling_center_id' => ['nullable', 'integer', 'min:1'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'waste_category_id' => ['nullable', 'integer', 'min:1'], 'format' => ['nullable', 'in:json,csv']]);
        $ids = $this->centerIds($request);
        $q = $this->stats->query($f, $ids);
        if (($f['format'] ?? 'json') === 'csv') {
            return response($this->stats->csv($q), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="center-submissions.csv"']);
        }

        return ApiResponse::success($this->stats->summary($q) + ['today' => $this->stats->today($ids)], 'Submission statistics retrieved successfully');
    }

    /** @return list<int> */
    private function centerIds(Request $request): array
    {
        return RecyclingCenter::query()->where('manager_id', $request->user()->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function authorizeCenter(RecyclingSubmission $s): void
    {
        Gate::authorize('handle', $s);
        abort_if($s->status === SubmissionStatus::Draft, 404);
    }

    private function present(Request $request, RecyclingSubmission $s, string $message, int $status = 200): JsonResponse
    {
        return ApiResponse::success((new RecyclingSubmissionResource($s->refresh()->load(self::WITH)))->forStaff()->detail()->resolve($request), $message, $status);
    }
}
