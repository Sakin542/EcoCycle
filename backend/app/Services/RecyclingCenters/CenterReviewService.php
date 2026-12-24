<?php

namespace App\Services\RecyclingCenters;

use App\Enums\PermissionSlug;
use App\Enums\ReviewReportStatus;
use App\Enums\ReviewStatus;
use App\Exceptions\ApiException;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterReview;
use App\Models\RecyclingCenterReviewReport;
use App\Models\RecyclingTransaction;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ratings and reviews (STEP 17).
 *
 * - Only a resident whose waste this center received may review it (reviewEligibility(): today
 *   through their pickups; STEP 18 adds direct deliveries in this one method).
 * - One review per center and resident (UNIQUE); they can edit or delete it.
 * - Managers of the center and staff cannot review it.
 * - The average counts published reviews only; none = "No reviews yet" (never 0).
 * - The manager replies once and may report a review; only an admin hides it, with a reason.
 */
class CenterReviewService
{
    public function __construct(private readonly CenterNotifier $notify) {}

    /**
     * Why this person may (or may not) review this center.
     *
     * @return array{allowed: bool, reason: ?string, recycling_transaction_id: ?int, collection_id: ?int}
     */
    public function reviewEligibility(User $user, RecyclingCenter $center): array
    {
        $no = fn (string $why) => ['allowed' => false, 'reason' => $why, 'recycling_transaction_id' => null, 'collection_id' => null];
        if ((int) $center->manager_id === (int) $user->id || $user->hasPermission(PermissionSlug::RecyclingCentersManage) || $user->hasPermission(PermissionSlug::RecyclingCenterManageOwn)) {
            return $no('Center managers and staff cannot review a center.');
        }
        // Received through one of their EcoCycle pickups (STEP 18 adds direct deliveries here).
        $tx = RecyclingTransaction::query()->where('recycling_center_id', $center->id)->whereNotNull('collection_id')
            ->whereHas('collection.collectionRequest', fn ($q) => $q->withTrashed()->where('user_id', $user->id))
            ->orderByDesc('transaction_date')->first(['id', 'collection_id']);
        if (! $tx) {
            return $no('You can review a center after it has received your waste.');
        }

        return ['allowed' => true, 'reason' => null, 'recycling_transaction_id' => $tx->id, 'collection_id' => $tx->collection_id];
    }

    /** @param array{rating: int, comment?: ?string} $data */
    public function create(RecyclingCenter $center, User $user, array $data): RecyclingCenterReview
    {
        $can = $this->reviewEligibility($user, $center);
        if (! $can['allowed']) {
            throw new ApiException($can['reason'], 403);
        }
        try {
            $review = new RecyclingCenterReview(['rating' => (int) $data['rating'], 'comment' => $this->clean($data['comment'] ?? null)]);
            $review->forceFill([
                'recycling_center_id' => $center->id, 'user_id' => $user->id, 'status' => ReviewStatus::Published,
                'recycling_transaction_id' => $can['recycling_transaction_id'], 'collection_id' => $can['collection_id'],
            ])->save();

            return $review;
        } catch (UniqueConstraintViolationException) {
            throw new ApiException('You already reviewed this center. Edit your review instead.', 409);
        }
    }

    /** @param array{rating?: int, comment?: ?string} $data */
    public function update(RecyclingCenterReview $review, array $data): RecyclingCenterReview
    {
        $review->fill(array_filter([
            'rating' => isset($data['rating']) ? (int) $data['rating'] : null,
        ], fn ($v) => $v !== null) + (array_key_exists('comment', $data) ? ['comment' => $this->clean($data['comment'])] : []));
        $review->save();

        return $review;
    }

    public function delete(RecyclingCenterReview $review): void
    {
        $review->delete();
    }

    public function reply(RecyclingCenterReview $review, User $manager, string $text): RecyclingCenterReview
    {
        return DB::transaction(function () use ($review, $manager, $text) {
            $review = RecyclingCenterReview::query()->lockForUpdate()->findOrFail($review->id);
            if ($review->reply !== null) {
                throw new ApiException('This review already has a reply.', 409);
            }
            $review->forceFill(['reply' => $this->clean($text), 'replied_by' => $manager->id, 'replied_at' => now()])->save();

            return $review;
        });
    }

    public function report(RecyclingCenterReview $review, User $manager, string $reason): RecyclingCenterReviewReport
    {
        try {
            $report = new RecyclingCenterReviewReport(['reason' => $this->clean($reason)]);
            $report->forceFill(['review_id' => $review->id, 'reported_by' => $manager->id, 'status' => ReviewReportStatus::Open])->save();
        } catch (UniqueConstraintViolationException) {
            throw new ApiException('You already reported this review.', 409);
        }
        $this->notify->reviewReported($review);

        return $report;
    }

    /** Admin only. Hidden reviews leave the average. */
    public function hide(RecyclingCenterReview $review, User $admin, string $reason): RecyclingCenterReview
    {
        $review->forceFill(['status' => ReviewStatus::Hidden, 'hidden_reason' => $reason, 'hidden_by' => $admin->id, 'hidden_at' => now()])->save();
        $review->reports()->where('status', ReviewReportStatus::Open->value)->update(['status' => ReviewReportStatus::Actioned->value, 'updated_at' => now()]);

        return $review;
    }

    public function unhide(RecyclingCenterReview $review): RecyclingCenterReview
    {
        $review->forceFill(['status' => ReviewStatus::Published, 'hidden_reason' => null, 'hidden_by' => null, 'hidden_at' => null])->save();
        $review->reports()->where('status', ReviewReportStatus::Open->value)->update(['status' => ReviewReportStatus::Dismissed->value, 'updated_at' => now()]);

        return $review;
    }

    /** @return array{average: ?float, count: int, label: string} */
    public function summary(RecyclingCenter $center): array
    {
        $row = RecyclingCenterReview::query()->where('recycling_center_id', $center->id)->where('status', ReviewStatus::Published->value)
            ->selectRaw('COUNT(*) AS n, AVG(rating) AS avg')->first();

        return $this->present((int) $row->n, $row->avg);
    }

    /** @return array{average: ?float, count: int, label: string} */
    public function present(int $count, mixed $avg): array
    {
        return $count === 0
            ? ['average' => null, 'count' => 0, 'label' => 'No reviews yet']
            : ['average' => round((float) $avg, 1), 'count' => $count, 'label' => number_format((float) $avg, 1).' from '.$count.' '.($count === 1 ? 'review' : 'reviews')];
    }

    /** Plain text only: tags removed, spaces tidied, length limited. */
    private function clean(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? '');
        $max = (int) config('ecocycle.recycling_centers.review_max_chars');
        if (mb_strlen($text) > $max) {
            throw ValidationException::withMessages(['comment' => "Keep it under {$max} characters."]);
        }

        return $text === '' ? null : $text;
    }
}
