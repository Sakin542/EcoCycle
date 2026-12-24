<?php

namespace App\Http\Controllers\API;

use App\Enums\CenterOperatingStatus;
use App\Enums\CollectionStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\RecyclingCenter\CenterRequest;
use App\Http\Requests\RecyclingCenter\HoursRequest;
use App\Http\Requests\RecyclingCenter\MaterialsRequest;
use App\Http\Requests\RecyclingCenter\MoveRecordRequest;
use App\Http\Requests\RecyclingCenter\ReceiveRequest;
use App\Http\Requests\RecyclingCenter\SpecialHourRequest;
use App\Http\Resources\CenterReviewResource;
use App\Http\Resources\RecyclingCenterResource;
use App\Http\Resources\RecyclingRecordResource;
use App\Http\Responses\ApiResponse;
use App\Models\Collection as CollectionRun;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterReview;
use App\Models\RecyclingCenterSpecialHour;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingTransaction;
use App\Services\RecyclingCenters\CenterCapacityService;
use App\Services\RecyclingCenters\CenterHoursService;
use App\Services\RecyclingCenters\CenterMaterialService;
use App\Services\RecyclingCenters\CenterNotifier;
use App\Services\RecyclingCenters\CenterReviewService;
use App\Services\RecyclingCenters\RecyclingRecordService;
use App\Services\RecyclingCenterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * /recycling-center (STEP 17), for Recycling Center Managers: only their own centers (another
 * center answers 404). Apply, details, hours, special dates, materials, operating status,
 * capacity, incoming waste, processing records, statistics and reviews.
 */
class ManagerRecyclingCenterController extends Controller
{
    use PaginatesResources;

    private const WITH = ['manager', 'hours', 'specialHours', 'materials.category', 'materials.item'];

    public function __construct(
        private readonly RecyclingCenterService $centers,
        private readonly CenterHoursService $hours,
        private readonly CenterMaterialService $materials,
        private readonly CenterCapacityService $capacity,
        private readonly RecyclingRecordService $records,
        private readonly CenterReviewService $reviews,
        private readonly CenterNotifier $notify,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $rows = RecyclingCenter::query()->with(self::WITH)->where('manager_id', $request->user()->id)->orderBy('name')->get();

        return ApiResponse::success($rows->map(fn ($c) => (new RecyclingCenterResource($c))->resolve($request))->values(), 'Your centers retrieved successfully');
    }

    public function store(CenterRequest $request): JsonResponse
    {
        $center = $this->centers->apply($request->user(), $request->safe()->except(['photo', 'license_file', 'manager_id']), $request->file('photo'), $request->file('license_file'));

        return $this->present($request, $center, 'Application sent. An admin will check it before residents can see the center.', 201);
    }

    public function show(Request $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('manage', $center);

        return $this->present($request, $center, 'Center retrieved successfully');
    }

    public function update(CenterRequest $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('manage', $center);
        $r = $this->centers->update($center, $request->user(), $request->safe()->except(['photo', 'license_file', 'manager_id']), $request->file('photo'), $request->file('license_file'));

        return $this->present($request, $r['center'], $r['pending'] ? 'Saved. These changes wait for an admin: '.implode(', ', $r['pending']).'.' : 'Center updated');
    }

    public function hours(HoursRequest $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('manage', $center);
        $this->hours->setWeekly($center, $request->validated('periods'));

        return $this->present($request, $center, 'Opening hours saved');
    }

    public function special(SpecialHourRequest $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('manage', $center);
        $this->hours->setSpecial($center, $request->validated());

        return $this->present($request, $center, 'Special date saved');
    }

    public function deleteSpecial(Request $request, RecyclingCenter $center, RecyclingCenterSpecialHour $special): JsonResponse
    {
        Gate::authorize('manage', $center);
        abort_unless($special->recycling_center_id === $center->id, 404);
        $special->delete();

        return $this->present($request, $center, 'Special date removed');
    }

    public function materials(MaterialsRequest $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('manage', $center);
        $rows = $this->materials->sync($center, $request->user(), $request->validated('materials'));
        $pending = $rows->filter(fn ($m) => $m->approval_status?->value === 'pending')->count();
        if ($pending) {
            $this->notify->materialsPending($center);
        }

        return $this->present($request, $center, $pending ? "Saved. {$pending} hazardous / e-waste / medical material(s) wait for admin approval." : 'Materials saved');
    }

    public function status(Request $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('manage', $center);
        $v = $request->validate([
            'operating_status' => ['required', Rule::enum(CenterOperatingStatus::class)],
            'status_note' => ['nullable', 'string', 'max:255'],
            'reopens_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return $this->present($request, $this->centers->setOperatingStatus($center, $v), 'Status updated');
    }

    public function capacity(Request $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('manage', $center);

        return ApiResponse::success($this->capacity->usage($center), 'Capacity retrieved successfully');
    }

    /** Collected pickups not received by any center yet (no resident details). */
    public function incoming(Request $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('manage', $center);
        $rows = CollectionRun::query()->with(['collectionRequest.category', 'collector.user'])
            ->whereIn('collection_status', [CollectionStatus::Collected->value, CollectionStatus::PartiallyCollected->value, CollectionStatus::Delivered->value])
            ->whereDoesntHave('recyclingTransactions')
            // STEP 18: pickups booked through a recycling submission are received under Submissions.
            ->whereNotIn('collection_request_id', RecyclingSubmission::query()->whereNotNull('collection_request_id')->select('collection_request_id'))
            ->orderByDesc('completed_at')->limit(100)->get();

        return ApiResponse::success($rows->map(fn (CollectionRun $r) => [
            'collection_id' => $r->id,
            'request_code' => $r->collectionRequest?->request_code,
            'status' => $r->collection_status?->value,
            'status_label' => $r->collection_status?->label(),
            'category' => $r->collectionRequest?->category ? ['id' => $r->collectionRequest->category->id, 'name' => $r->collectionRequest->category->name] : null,
            'weight_kg' => $r->actual_weight !== null ? (float) $r->actual_weight : null,
            'collector' => $r->collector?->user?->name,
            'collected_at' => $r->completed_at?->toIso8601String(),
        ])->values(), 'Incoming waste retrieved successfully');
    }

    public function recordList(Request $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('manage', $center);
        $f = $request->validate(['status' => ['nullable', 'string', 'max:20'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'per_page' => ['nullable', 'integer', 'max:100'], 'page' => ['nullable', 'integer']]);
        $page = $this->records->query($f, [$center->id])->with(['category', 'collection.collectionRequest', 'receiver', 'logs.changer'])
            ->orderByDesc('transaction_date')->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn ($t) => (new RecyclingRecordResource($t))->resolve($request), 'Records retrieved successfully');
    }

    public function receive(ReceiveRequest $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('manage', $center);
        $tx = $this->records->receive($center, $request->user(), $request->validated());
        $usage = $this->capacity->usage($center);
        if ($usage['suggest_full']) {
            $this->notify->storageFull($center);
        }

        return ApiResponse::success((new RecyclingRecordResource($tx->load(['category', 'collection.collectionRequest', 'receiver', 'logs.changer'])))->resolve($request) + ['capacity' => $usage], 'Waste received', 201);
    }

    public function move(MoveRecordRequest $request, RecyclingCenter $center, RecyclingTransaction $record): JsonResponse
    {
        Gate::authorize('manage', $center);
        abort_unless($record->recycling_center_id === $center->id, 404);
        $tx = $this->records->move($record, $request->user(), $request->validated());

        return ApiResponse::success((new RecyclingRecordResource($tx->load(['category', 'collection.collectionRequest', 'receiver', 'logs.changer'])))->resolve($request), 'Record updated');
    }

    public function statistics(Request $request, RecyclingCenter $center): JsonResponse|Response
    {
        Gate::authorize('manage', $center);
        $f = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'format' => ['nullable', 'in:json,csv']]);
        if (($f['format'] ?? 'json') === 'csv') {
            return response($this->records->csv($f, [$center->id]), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$center->center_code}-records.csv\""]);
        }

        return ApiResponse::success($this->records->statistics($f, [$center->id]), 'Statistics retrieved successfully');
    }

    public function reviewList(Request $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('manage', $center);
        $page = RecyclingCenterReview::query()->with(['user', 'reports'])->where('recycling_center_id', $center->id)->orderByDesc('created_at')->paginate(20);

        return $this->paginated($page, $request, fn ($r) => (new CenterReviewResource($r))->forStaff()->resolve($request), 'Reviews retrieved successfully');
    }

    public function reply(Request $request, RecyclingCenter $center, RecyclingCenterReview $review): JsonResponse
    {
        Gate::authorize('manage', $center);
        abort_unless($review->recycling_center_id === $center->id, 404);
        $v = $request->validate(['reply' => ['required', 'string', 'max:'.(int) config('ecocycle.recycling_centers.reply_max_chars')]]);

        return ApiResponse::success((new CenterReviewResource($this->reviews->reply($review, $request->user(), $v['reply'])->load(['user', 'reports'])))->forStaff()->resolve($request), 'Reply posted');
    }

    public function report(Request $request, RecyclingCenter $center, RecyclingCenterReview $review): JsonResponse
    {
        Gate::authorize('manage', $center);
        abort_unless($review->recycling_center_id === $center->id, 404);
        $v = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->reviews->report($review, $request->user(), $v['reason']);

        return ApiResponse::success(null, 'Review reported to the admins', 201);
    }

    private function present(Request $request, RecyclingCenter $center, string $message, int $status = 200): JsonResponse
    {
        return ApiResponse::success((new RecyclingCenterResource($center->refresh()->load(self::WITH)))->resolve($request), $message, $status);
    }
}
