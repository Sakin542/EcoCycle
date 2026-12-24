<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\RecyclingCenter\ReviewRequest;
use App\Http\Resources\CenterReviewResource;
use App\Http\Responses\ApiResponse;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterReview;
use App\Services\RecyclingCenters\CenterReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Residents' own reviews (STEP 17): create, edit, delete. Somebody else's review answers 404. */
class CenterReviewController extends Controller
{
    public function __construct(private readonly CenterReviewService $reviews) {}

    public function store(ReviewRequest $request, RecyclingCenter $center): JsonResponse
    {
        Gate::authorize('viewPublic', $center);
        $review = $this->reviews->create($center, $request->user(), $request->validated());

        return ApiResponse::success((new CenterReviewResource($review->load('user')))->resolve($request), 'Thank you for your review', 201);
    }

    public function update(ReviewRequest $request, RecyclingCenter $center, RecyclingCenterReview $review): JsonResponse
    {
        $this->mine($request, $center, $review);

        return ApiResponse::success((new CenterReviewResource($this->reviews->update($review, $request->validated())->load('user')))->resolve($request), 'Review updated');
    }

    public function destroy(Request $request, RecyclingCenter $center, RecyclingCenterReview $review): JsonResponse
    {
        $this->mine($request, $center, $review);
        $this->reviews->delete($review);

        return ApiResponse::success(null, 'Review deleted');
    }

    private function mine(Request $request, RecyclingCenter $center, RecyclingCenterReview $review): void
    {
        abort_unless($review->recycling_center_id === $center->id && $review->user_id === $request->user()->id, 404, 'Review not found.');
    }
}
