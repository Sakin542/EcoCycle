<?php

namespace App\Services\Recycling;

use App\Enums\CollectionRequestStatus;
use App\Enums\SubmissionMethod;
use App\Enums\SubmissionStatus;
use App\Models\CollectionRequest;
use App\Models\RecyclingSubmission;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a pickup submission in step with its collection request, and runs the daily jobs
 * (STEP 18). The pickup flow itself is unchanged: this only listens to it.
 *
 * - rejected by staff → submission rejected (with the reason);
 * - cancelled (by the resident, staff, or because the center rejected it) → submission cancelled;
 * - rescheduled → the submission's date and slot follow;
 * - missed, collected → a history note (the center receives a collected pickup at the counter).
 */
class SubmissionLifecycle
{
    public function __construct(
        private readonly RecyclingSubmissionService $submissions,
        private readonly SubmissionNotifier $notify,
    ) {}

    public static function register(): void
    {
        CollectionRequest::saved(function (CollectionRequest $request) {
            if ($request->wasChanged(['status', 'requested_date', 'pickup_time_slot_id'])) {
                app(self::class)->pickupChanged($request);
            }
        });
    }

    public function pickupChanged(CollectionRequest $request): void
    {
        $s = RecyclingSubmission::query()->where('collection_request_id', $request->id)->first();
        if (! $s || $s->status->isFinal()) {
            return;
        }
        $status = $request->status;
        $rejected = false;
        if ($request->wasChanged('status')) {
            match ($status) {
                CollectionRequestStatus::Rejected => (function () use ($s, $request, &$rejected) {
                    $reason = 'The pickup was not accepted'.($request->rejection_reason ? ': '.$request->rejection_reason : '.');
                    $s->forceFill(['reason' => mb_substr($reason, 0, 250)]);
                    $this->submissions->move($s, SubmissionStatus::Rejected, null, $reason);
                    $rejected = true;
                })(),
                CollectionRequestStatus::Cancelled => (function () use ($s, $request) {
                    $s->forceFill(['cancelled_at' => now(), 'reason' => mb_substr('The pickup was cancelled'.($request->cancellation_reason ? ': '.$request->cancellation_reason : '.'), 0, 250)]);
                    $this->submissions->move($s, SubmissionStatus::Cancelled, null, 'The pickup was cancelled.');
                })(),
                CollectionRequestStatus::Missed => $this->submissions->history($s, $s->status, $s->status, null, 'The pickup was missed; it will be rescheduled.'),
                CollectionRequestStatus::Completed, CollectionRequestStatus::PartiallyCompleted => $this->submissions->history($s, $s->status, $s->status, null, 'Collected; on its way to the center.'),
                default => null,
            };
        }
        if (! $s->status->isFinal() && $request->wasChanged(['requested_date', 'pickup_time_slot_id'])) {
            $s->forceFill(['planned_date' => $request->requested_date, 'pickup_time_slot_id' => $request->pickup_time_slot_id])->save();
            $this->submissions->history($s, $s->status, $s->status, null, 'Pickup moved to '.$s->planned_date->format('D j M').'.');
        }
        if ($rejected) {
            DB::afterCommit(fn () => $this->notify->rejected($s->refresh()));
        }
    }

    /** Drop-offs that did not arrive, N days after the planned date. Safe to run twice. */
    public function expireDue(): int
    {
        $before = now(config('ecocycle.recycling.timezone'))->startOfDay()->subDays((int) config('ecocycle.recycling.expire_after_days'))->toDateString();
        $n = 0;
        RecyclingSubmission::query()->where('method', SubmissionMethod::DropOff->value)
            ->whereIn('status', [SubmissionStatus::Draft->value, SubmissionStatus::Submitted->value, SubmissionStatus::Accepted->value])
            ->whereDate('planned_date', '<', $before)->pluck('id')
            ->each(function (int $id) use (&$n) {
                $s = DB::transaction(function () use ($id) {
                    $s = RecyclingSubmission::query()->lockForUpdate()->find($id);
                    if (! $s || ! in_array($s->status, [SubmissionStatus::Draft, SubmissionStatus::Submitted, SubmissionStatus::Accepted], true)) {
                        return null;
                    }
                    $wasDraft = $s->status === SubmissionStatus::Draft;
                    $s->forceFill(['expired_at' => now(), 'reason' => 'The drop-off did not arrive.']);
                    $this->submissions->move($s, SubmissionStatus::Expired, null, 'Expired: the drop-off did not arrive within '.config('ecocycle.recycling.expire_after_days').' days.');

                    return [$s, $wasDraft];
                });
                if ($s) {
                    $n++;
                    if (! $s[1]) {
                        $this->notify->expired($s[0]);
                    }
                }
            });

        return $n;
    }

    /** The day before a drop-off: one reminder per submission and date. */
    public function remindTomorrow(): int
    {
        $tomorrow = now(config('ecocycle.recycling.timezone'))->addDay()->toDateString();
        $n = 0;
        RecyclingSubmission::query()->where('method', SubmissionMethod::DropOff->value)
            ->whereIn('status', [SubmissionStatus::Submitted->value, SubmissionStatus::Accepted->value])
            ->whereDate('planned_date', $tomorrow)
            ->where(fn ($q) => $q->whereNull('reminded_for')->orWhereDate('reminded_for', '!=', $tomorrow))
            ->with(['user', 'center'])->get()
            ->each(function (RecyclingSubmission $s) use (&$n, $tomorrow) {
                $this->notify->reminder($s);
                $s->forceFill(['reminded_for' => $tomorrow])->saveQuietly();
                $n++;
            });

        return $n;
    }
}
