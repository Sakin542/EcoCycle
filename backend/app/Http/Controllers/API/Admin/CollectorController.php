<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\VerificationStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collector\CollectorVerificationRequest;
use App\Http\Requests\Collector\StoreCollectorRequest;
use App\Http\Resources\CollectorResource;
use App\Http\Responses\ApiResponse;
use App\Models\Collector;
use App\Services\CollectorService;
use App\Services\CollectorStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /admin/collectors (STEP 11); routes require pickups.manage. */
class CollectorController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly CollectorService $collectors) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'verification_status' => ['nullable', Rule::enum(VerificationStatus::class)],
            'availability_status' => ['nullable', 'string', 'max:20'],
            'service_area' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->paginated($this->collectors->paginate($filters), $request, fn ($c) => (new CollectorResource($c))->resolve($request), 'Collectors retrieved successfully');
    }

    /** Users who can be registered as collectors. */
    public function candidates(Request $request): JsonResponse
    {
        $search = $request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? null;

        return ApiResponse::success($this->collectors->candidates($request->user(), $search)->map(fn ($u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'roles' => $u->roles->pluck('slug')->values(),
        ])->values(), 'Candidates retrieved successfully');
    }

    public function stats(Request $request, CollectorStatsService $stats): JsonResponse
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;

        return ApiResponse::success($stats->forTeam($stats->date($date)), 'Collection statistics retrieved successfully');
    }

    public function store(StoreCollectorRequest $request): JsonResponse
    {
        $collector = $this->collectors->register($request->user(), $request->validated());

        return ApiResponse::success(new CollectorResource($this->collectors->loadDetail($collector)), 'Collector registered. Verify them to give them the collector role.', 201);
    }

    public function show(Collector $collector): JsonResponse
    {
        return ApiResponse::success(new CollectorResource($this->collectors->loadDetail($collector)), 'Collector retrieved successfully');
    }

    public function update(StoreCollectorRequest $request, Collector $collector): JsonResponse
    {
        $updated = $this->collectors->update($collector, $request->validated());

        return ApiResponse::success(new CollectorResource($this->collectors->loadDetail($updated)), 'Collector updated');
    }

    public function verification(CollectorVerificationRequest $request, Collector $collector): JsonResponse
    {
        $decision = VerificationStatus::from($request->validated('decision'));
        $updated = $this->collectors->decide($collector, $request->user(), $decision, $request->validated('note'));

        return ApiResponse::success(new CollectorResource($this->collectors->loadDetail($updated)),
            $decision === VerificationStatus::Verified ? 'Collector verified and given the collector role' : 'Collector rejected');
    }
}
