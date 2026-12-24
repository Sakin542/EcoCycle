<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\ReviewReportStatus;
use App\Enums\RoleSlug;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\RecyclingCenter\CenterRequest;
use App\Http\Requests\RecyclingCenter\CorrectRecordRequest;
use App\Http\Resources\CenterReviewResource;
use App\Http\Resources\RecyclingCenterResource;
use App\Http\Resources\RecyclingRecordResource;
use App\Http\Responses\ApiResponse;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterMaterial;
use App\Models\RecyclingCenterReview;
use App\Models\RecyclingCenterReviewReport;
use App\Models\RecyclingTransaction;
use App\Models\User;
use App\Services\RecyclingCenters\CenterMaterialService;
use App\Services\RecyclingCenters\CenterReviewService;
use App\Services\RecyclingCenters\RecyclingRecordService;
use App\Services\RecyclingCenterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * /admin/recycling-centers (STEP 17), needs recycling-centers.manage: every center (archived ones
 * too), the verification queue, managers, changes and materials waiting, archive and restore,
 * review moderation, statistics and record corrections.
 */
class RecyclingCenterController extends Controller
{
    use PaginatesResources;

    private const WITH = ['manager', 'hours', 'specialHours', 'materials.category', 'materials.item'];

    public function __construct(
        private readonly RecyclingCenterService $centers,
        private readonly CenterMaterialService $materials,
        private readonly CenterReviewService $reviews,
        private readonly RecyclingRecordService $records,
    ) {}

    /** ?queue=verification|changes|materials|license, status, search, archived=with|only */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'queue' => ['nullable', 'in:verification,changes,materials,license'],
            'verification_status' => ['nullable', 'in:pending,verified,rejected'],
            'search' => ['nullable', 'string', 'max:100'],
            'archived' => ['nullable', 'in:with,only'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $q = RecyclingCenter::query()->with(self::WITH)
            ->when(($f['archived'] ?? null) === 'with', fn ($x) => $x->withTrashed())
            ->when(($f['archived'] ?? null) === 'only', fn ($x) => $x->onlyTrashed())
            ->when(! empty($f['verification_status']), fn ($x) => $x->where('verification_status', $f['verification_status']))
            ->when(($f['queue'] ?? null) === 'verification', fn ($x) => $x->where('verification_status', 'pending'))
            ->when(($f['queue'] ?? null) === 'changes', fn ($x) => $x->whereNotNull('pending_changes'))
            ->when(($f['queue'] ?? null) === 'materials', fn ($x) => $x->whereHas('materials', fn ($m) => $m->where('approval_status', 'pending')))
            ->when(($f['queue'] ?? null) === 'license', fn ($x) => $x->whereNotNull('license_expires_on')->whereDate('license_expires_on', '<=', now()->addDays((int) config('ecocycle.recycling_centers.license_warning_days'))->toDateString()))
            ->when(trim((string) ($f['search'] ?? '')) !== '', function ($x) use ($f) {
                $like = '%'.addcslashes(trim($f['search']), '%_\\').'%';
                $x->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('center_code', 'like', $like)->orWhere('registration_number', 'like', $like)->orWhere('district', 'like', $like)->orWhere('area', 'like', $like));
            });
        $page = $q->orderByRaw("FIELD(verification_status, 'pending', 'rejected', 'verified')")->orderBy('name')->paginate((int) ($f['per_page'] ?? 25));
        $response = $this->paginated($page, $request, fn ($c) => (new RecyclingCenterResource($c))->resolve($request), 'Recycling centers retrieved successfully');
        $body = $response->getData(true);
        $body['meta']['queues'] = [
            'verification' => RecyclingCenter::query()->where('verification_status', 'pending')->count(),
            'changes' => RecyclingCenter::query()->whereNotNull('pending_changes')->count(),
            'materials' => RecyclingCenterMaterial::query()->where('approval_status', 'pending')->distinct('recycling_center_id')->count('recycling_center_id'),
            'reports' => RecyclingCenterReviewReport::query()->where('status', ReviewReportStatus::Open->value)->count(),
        ];

        return $response->setData($body);
    }

    public function show(Request $request, int $center): JsonResponse
    {
        return $this->present($request, RecyclingCenter::withTrashed()->findOrFail($center), 'Recycling center retrieved successfully');
    }

    public function store(CenterRequest $request): JsonResponse
    {
        $data = $request->safe()->except(['photo', 'license_file']);
        if (! empty($data['manager_id'])) {
            $this->managerOnly((int) $data['manager_id']);
        }
        $center = $this->centers->create($request->user(), $data, $request->file('photo'), $request->file('license_file'));

        return $this->present($request, $center, 'Recycling center created', 201);
    }

    public function update(CenterRequest $request, RecyclingCenter $center): JsonResponse
    {
        $r = $this->centers->update($center, $request->user(), $request->safe()->except(['photo', 'license_file', 'manager_id']), $request->file('photo'), $request->file('license_file'));

        return $this->present($request, $r['center'], 'Recycling center updated');
    }

    public function verify(Request $request, RecyclingCenter $center): JsonResponse
    {
        return $this->present($request, $this->centers->verify($center, $request->user()), 'Center verified: residents can see it now');
    }

    public function reject(Request $request, RecyclingCenter $center): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->present($request, $this->centers->reject($center, $request->user(), $v['reason']), 'Application rejected');
    }

    public function manager(Request $request, RecyclingCenter $center): JsonResponse
    {
        $v = $request->validate(['manager_id' => ['nullable', 'integer', 'min:1']]);

        return $this->present($request, $this->centers->assignManager($center, $v['manager_id'] ?? null), 'Manager saved');
    }

    /** Users with the Recycling Center Manager role (for the manager picker). */
    public function managers(): JsonResponse
    {
        $rows = User::query()->whereHas('roles', fn ($q) => $q->where('slug', RoleSlug::RecyclingCenterManager->value))->orderBy('name')->get(['id', 'name', 'email']);

        return ApiResponse::success($rows, 'Managers retrieved successfully');
    }

    public function changes(Request $request, RecyclingCenter $center): JsonResponse
    {
        $v = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:255']]);

        return $this->present($request, $this->centers->decideChanges($center, $request->user(), (bool) $v['approve'], $v['note'] ?? null), $v['approve'] ? 'Changes approved' : 'Changes rejected');
    }

    public function material(Request $request, RecyclingCenter $center, RecyclingCenterMaterial $material): JsonResponse
    {
        abort_unless($material->recycling_center_id === $center->id, 404);
        $v = $request->validate(['approve' => ['required', 'boolean']]);
        $this->materials->decide($material, $request->user(), (bool) $v['approve']);

        return $this->present($request, $center, $v['approve'] ? 'Material approved' : 'Material not approved');
    }

    public function archive(Request $request, RecyclingCenter $center): JsonResponse
    {
        return $this->present($request, $this->centers->archive($center), 'Center archived');
    }

    public function restore(Request $request, int $center): JsonResponse
    {
        return $this->present($request, $this->centers->restore(RecyclingCenter::onlyTrashed()->findOrFail($center)), 'Center restored');
    }

    /** ?status=published|hidden|reported */
    public function reviewList(Request $request): JsonResponse
    {
        $v = $request->validate(['status' => ['nullable', 'in:published,hidden,reported'], 'recycling_center_id' => ['nullable', 'integer']]);
        $page = RecyclingCenterReview::query()->with(['user', 'reports', 'center'])
            ->when(($v['status'] ?? null) === 'reported', fn ($q) => $q->whereHas('reports', fn ($r) => $r->where('status', ReviewReportStatus::Open->value)))
            ->when(in_array($v['status'] ?? null, ['published', 'hidden'], true), fn ($q) => $q->where('status', $v['status']))
            ->when(! empty($v['recycling_center_id']), fn ($q) => $q->where('recycling_center_id', $v['recycling_center_id']))
            ->orderByDesc('created_at')->paginate(25);

        return $this->paginated($page, $request, fn ($r) => (new CenterReviewResource($r))->forStaff()->resolve($request), 'Reviews retrieved successfully');
    }

    public function hideReview(Request $request, RecyclingCenterReview $review): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return ApiResponse::success((new CenterReviewResource($this->reviews->hide($review, $request->user(), $v['reason'])->load(['user', 'reports', 'center'])))->forStaff()->resolve($request), 'Review hidden');
    }

    public function unhideReview(Request $request, RecyclingCenterReview $review): JsonResponse
    {
        return ApiResponse::success((new CenterReviewResource($this->reviews->unhide($review)->load(['user', 'reports', 'center'])))->forStaff()->resolve($request), 'Review published again');
    }

    public function statistics(Request $request): JsonResponse|Response
    {
        $f = $request->validate(['recycling_center_id' => ['nullable', 'integer'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'format' => ['nullable', 'in:json,csv']]);
        if (($f['format'] ?? 'json') === 'csv') {
            return response($this->records->csv($f), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="recycling-records.csv"']);
        }

        return ApiResponse::success($this->records->statistics($f), 'Statistics retrieved successfully');
    }

    public function correct(CorrectRecordRequest $request, RecyclingTransaction $record): JsonResponse
    {
        $tx = $this->records->correct($record, $request->user(), $request->validated());

        return ApiResponse::success((new RecyclingRecordResource($tx->load(['category', 'recyclingCenter', 'logs.changer'])))->resolve($request), 'Record corrected');
    }

    private function managerOnly(int $userId): void
    {
        if (! User::query()->whereKey($userId)->whereHas('roles', fn ($q) => $q->where('slug', RoleSlug::RecyclingCenterManager->value))->exists()) {
            throw ValidationException::withMessages(['manager_id' => 'Choose a user with the Recycling Center Manager role.']);
        }
    }

    private function present(Request $request, RecyclingCenter $center, string $message, int $status = 200): JsonResponse
    {
        $center = RecyclingCenter::withTrashed()->with(self::WITH)->findOrFail($center->id);

        return ApiResponse::success((new RecyclingCenterResource($center))->resolve($request), $message, $status);
    }
}
