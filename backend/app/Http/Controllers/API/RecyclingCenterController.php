<?php

namespace App\Http\Controllers\API;

use App\Enums\ReviewStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Resources\CenterReviewResource;
use App\Http\Resources\PublicRecyclingCenterResource;
use App\Http\Responses\ApiResponse;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterReview;
use App\Services\RecyclingCenters\CenterReviewService;
use App\Services\RecyclingCenterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * /recycling-centers (STEP 17, signed in, like before): verified and active centers with public
 * fields only. List (search, area, material, open now, rating, distance), map, detail, reviews.
 */
class RecyclingCenterController extends Controller
{
    use PaginatesResources;

    public function __construct(
        private readonly RecyclingCenterService $centers,
        private readonly CenterReviewService $reviews,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $rows = $this->centers->publicList($this->filters($request));

        return ApiResponse::success($rows->map(fn ($r) => (new PublicRecyclingCenterResource($r['center']))->withExtras($r['distance_m'], $r['open'], $r['rating'])->resolve($request))->values(),
            'Recycling centers retrieved successfully', meta: ['count' => $rows->count()]);
    }

    /** The same centers, only what a map needs. */
    public function map(Request $request): JsonResponse
    {
        $rows = $this->centers->publicList($this->filters($request));

        return ApiResponse::success($rows->filter(fn ($r) => $r['center']->latitude !== null)->map(fn ($r) => [
            'id' => $r['center']->id, 'name' => $r['center']->name, 'latitude' => (float) $r['center']->latitude, 'longitude' => (float) $r['center']->longitude,
            'operating_status' => $r['center']->operating_status?->value, 'open' => $r['open']['state'], 'open_label' => $r['open']['label'],
            'rating' => $r['rating']['average'], 'distance_m' => $r['distance_m'],
        ])->values(), 'Recycling center map retrieved successfully');
    }

    public function show(Request $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('viewPublic', $center);
        $center->load(['hours', 'specialHours', 'materials.category', 'materials.item']);
        $mine = RecyclingCenterReview::query()->with('user')->where('recycling_center_id', $center->id)->where('user_id', $request->user()->id)->first();

        return ApiResponse::success((new PublicRecyclingCenterResource($center))->withExtras(null, null, $this->reviews->summary($center))->detail()->resolve($request) + [
            'my_review' => $mine ? (new CenterReviewResource($mine))->resolve($request) : null,
            'can_review' => $this->reviews->reviewEligibility($request->user(), $center),
        ], 'Recycling center retrieved successfully');
    }

    public function reviews(Request $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('viewPublic', $center);
        $page = RecyclingCenterReview::query()->with('user')->where('recycling_center_id', $center->id)->where('status', ReviewStatus::Published->value)
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(min(50, (int) $request->integer('per_page', 10)));

        return $this->paginated($page, $request, fn ($r) => (new CenterReviewResource($r))->resolve($request), 'Reviews retrieved successfully');
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'area' => ['nullable', 'string', 'max:100'],
            'waste_category_id' => ['nullable', 'integer', 'min:1'],
            'open_now' => ['nullable', 'boolean'],
            'min_rating' => ['nullable', 'numeric', 'between:1,5'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'min:0.5', 'max:'.(int) config('ecocycle.recycling_centers.max_search_radius_km')],
        ]);
    }
}
