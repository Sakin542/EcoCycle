<?php

namespace App\Services\WasteBank;

use App\Enums\BankTransactionType;
use App\Enums\CorrectionStatus;
use App\Enums\DepositStatus;
use App\Enums\LedgerDirection;
use App\Enums\MaterialGrade;
use App\Enums\RewardType;
use App\Enums\SubmissionStatus;
use App\Exceptions\ApiException;
use App\Models\AuditLog;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Models\Reward;
use App\Models\User;
use App\Models\WasteBank;
use App\Models\WasteBankCorrection;
use App\Models\WasteBankDeposit;
use App\Models\WasteBankDepositItem;
use App\Services\RewardService;
use App\Services\WasteBankService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 19 Part B: the money and points a completed recycling submission earns.
 *
 * - Only accepted weight and the FINAL grade chosen by staff count; never the AI suggestion,
 *   the resident's estimate or anything the resident typed.
 * - Price = the active price valid on the day the center received the material (Asia/Dhaka),
 *   chosen in MaterialPriceService::resolve() order.
 * - Line value = accepted kg x price, rounded half up to 2 decimals; total = sum of the rounded
 *   lines. Rejected weight has no value. Nothing accepted = no money entry.
 * - A missing price = pending_price (no money, never 0, never a part); a total above the review
 *   limit = pending_review. Otherwise credited at once.
 * - At most one deposit per submission: the submission row is locked, and
 *   waste_bank_deposits.recycling_submission_id is UNIQUE (two workers, a retry or an event sent
 *   twice all end with one deposit).
 */
class DepositService
{
    public function __construct(
        private readonly WasteBankService $banks,
        private readonly RewardService $rewards,
        private readonly MaterialPriceService $prices,
        private readonly WasteBankNotifier $notify,
    ) {}

    /**
     * False until the Step 19 migration has run on this database (the code is live before the
     * tables are: a Step 18 correction or a completed submission must never fail because of it).
     */
    public function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('waste_bank_deposits') && Schema::hasTable('material_prices');
    }

    /** Is the automatic deposit switched on for a submission received on this Dhaka date? */
    public function enabledFor(?string $receivedOn): bool
    {
        $from = config('ecocycle.waste_bank.deposits_from');

        return $from && $receivedOn && $receivedOn >= (string) $from;
    }

    /**
     * Creates the deposit of a completed submission, once. Returns the existing one if it is
     * already there. `$force` skips the start-date switch (only for tests and the admin).
     */
    public function createFor(int $submissionId, bool $force = false): ?WasteBankDeposit
    {
        if (! $this->ready()) {
            return null;
        }
        $after = [];
        try {
            $deposit = DB::transaction(function () use ($submissionId, $force, &$after) {
                /** @var RecyclingSubmission|null $s */
                $s = RecyclingSubmission::query()->lockForUpdate()->find($submissionId);
                if (! $s || $s->status !== SubmissionStatus::Completed) {
                    return null;
                }
                if ($existing = WasteBankDeposit::query()->where('recycling_submission_id', $s->id)->first()) {
                    return $existing;
                }
                $receivedOn = $this->receivedOn($s);
                if (! $force && ! $this->enabledFor($receivedOn)) {
                    return null;
                }
                $bank = $this->banks->accountFor(User::withTrashed()->findOrFail($s->user_id));
                $d = new WasteBankDeposit;
                $d->forceFill([
                    'deposit_code' => $this->code(),
                    'waste_bank_id' => $bank->id,
                    'recycling_submission_id' => $s->id,
                    'recycling_center_id' => $s->recycling_center_id,
                    'received_on' => $receivedOn,
                    'status' => DepositStatus::PendingPrice,
                ])->save();
                $this->buildLines($d, $s);
                $after = $this->settle($d);

                return $d;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Another worker created it a moment earlier.
            return WasteBankDeposit::query()->where('recycling_submission_id', $submissionId)->first();
        }
        $this->afterCommit($deposit, $after);

        return $deposit?->refresh();
    }

    /** A deposit waiting for a price is calculated again (a price was added). */
    public function recalculate(WasteBankDeposit $deposit): WasteBankDeposit
    {
        $after = [];
        $d = DB::transaction(function () use ($deposit, &$after) {
            $d = WasteBankDeposit::query()->lockForUpdate()->findOrFail($deposit->id);
            if ($d->status !== DepositStatus::PendingPrice) {
                return $d;
            }
            $after = $this->settle($d);

            return $d;
        });
        $this->afterCommit($d, $after);

        return $d->refresh();
    }

    /** Recalculates every deposit that waits for a price (after a new price, and hourly). */
    public function retryPending(?int $categoryId = null): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $n = 0;
        WasteBankDeposit::query()->where('status', DepositStatus::PendingPrice->value)
            ->when($categoryId, fn ($q) => $q->whereHas('items', fn ($q) => $q->where('waste_category_id', $categoryId)))
            ->orderBy('id')->pluck('id')
            ->each(function (int $id) use (&$n) {
                if ($this->recalculate(WasteBankDeposit::query()->findOrFail($id))->status !== DepositStatus::PendingPrice) {
                    $n++;
                }
            });

        return $n;
    }

    /** Admin: a deposit above the review limit is credited. Nobody approves their own. */
    public function approve(WasteBankDeposit $deposit, User $admin): WasteBankDeposit
    {
        $after = [];
        $d = DB::transaction(function () use ($deposit, $admin, &$after) {
            $d = WasteBankDeposit::query()->lockForUpdate()->findOrFail($deposit->id);
            $this->banks->assertNotOwn(WasteBank::query()->findOrFail($d->waste_bank_id), $admin);
            if ($d->status !== DepositStatus::PendingReview) {
                throw new ApiException('This deposit is not waiting for review.', 409);
            }
            $d->forceFill(['reviewed_by' => $admin->id, 'reviewed_at' => now()]);
            $after = $this->credit($d, $admin);

            return $d;
        });
        $this->afterCommit($d, $after);

        return $d->refresh();
    }

    public function reject(WasteBankDeposit $deposit, User $admin, string $reason): WasteBankDeposit
    {
        $d = DB::transaction(function () use ($deposit, $admin, $reason) {
            $d = WasteBankDeposit::query()->lockForUpdate()->findOrFail($deposit->id);
            $this->banks->assertNotOwn(WasteBank::query()->findOrFail($d->waste_bank_id), $admin);
            if (! in_array($d->status, [DepositStatus::PendingReview, DepositStatus::PendingPrice], true)) {
                throw new ApiException('Only a deposit that waits can be rejected. Reverse a credited one instead.', 409);
            }
            $d->forceFill(['status' => DepositStatus::Rejected, 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'reason' => mb_substr($reason, 0, 255)])->save();

            return $d;
        });
        $this->notify->depositRejected($d->load(['bank.user', 'center']));

        return $d;
    }

    /**
     * Step 18 correction of a deposited material. Called inside the correction's transaction
     * with the item already saved. A credited deposit gets ONE adjustment entry (and one points
     * entry) for the difference, at the deposit's original price; the old entries never change.
     * If the resident already spent the money, nothing is taken: the correction waits for an admin.
     */
    public function corrected(RecyclingSubmissionItem $item, User $admin, string $reason): ?WasteBankCorrection
    {
        if (! $this->ready()) {
            return null;
        }
        /** @var WasteBankDeposit|null $d */
        $d = WasteBankDeposit::query()->where('recycling_submission_id', $item->recycling_submission_id)->lockForUpdate()->first();
        if (! $d) {
            return null; // no deposit yet: the hourly run or the listener uses the corrected values
        }
        $submission = RecyclingSubmission::query()->findOrFail($item->recycling_submission_id);
        if (in_array($d->status, [DepositStatus::PendingPrice, DepositStatus::PendingReview], true)
            || ($d->status === DepositStatus::Rejected && $d->reviewed_by === null)) {
            // Nothing was paid yet: rebuild the lines from the corrected values and decide again.
            $d->items()->delete();
            $d->forceFill(['status' => DepositStatus::PendingPrice, 'reason' => null])->save();
            $this->buildLines($d, $submission);
            $after = $this->settle($d);
            DB::afterCommit(fn () => $this->afterCommit($d->refresh(), $after));

            return null;
        }
        if ($d->status !== DepositStatus::Credited) {
            return null; // rejected by an admin or reversed: no money follows
        }

        $line = WasteBankDepositItem::query()->where('waste_bank_deposit_id', $d->id)->where('recycling_submission_item_id', $item->id)->first();
        $before = $this->currentLine($d, $item, $line);
        $after = $this->lineState($item, $d, $line);
        if ($after === null) {
            $c = $this->saveCorrection($d, $item, $admin, $reason, $before, ['missing_price' => true] + $this->rawState($item), '0.00', 0, CorrectionStatus::Waiting,
                'No price for the new grade on '.$d->received_on->toDateString().'.');
            DB::afterCommit(fn () => $this->notify->correction($c->load('deposit.bank.user')));

            return $c;
        }
        $valueChange = Money::sub($after['value'], $before['value']);
        $pointsNow = $this->pointsNow($d);
        $pointsTotalAfter = $this->pointsFor($d, $item->id, $after['points_basis']);
        $pointsChange = $pointsTotalAfter - $pointsNow;
        if (Money::isZero($valueChange) && $pointsChange === 0) {
            return null;
        }

        $bank = WasteBank::query()->lockForUpdate()->findOrFail($d->waste_bank_id);
        $user = User::withTrashed()->findOrFail($bank->user_id);
        $moneyShort = Money::isNegative($valueChange) && Money::cmp($bank->available(), Money::abs($valueChange)) < 0;
        $pointsShort = $pointsChange < 0 && $user->rewardPointsBalance() < -$pointsChange;
        if ($moneyShort || $pointsShort) {
            $c = $this->saveCorrection($d, $item, $admin, $reason, $before, $after, $valueChange, $pointsChange, CorrectionStatus::Waiting,
                $moneyShort ? 'The resident already spent the money.' : 'The resident already used the points.');
        } else {
            $c = $this->saveCorrection($d, $item, $admin, $reason, $before, $after, $valueChange, $pointsChange, CorrectionStatus::Applied, null);
            $this->applyCorrection($c, $bank, $user, $admin);
        }
        DB::afterCommit(fn () => $this->notify->correction($c->fresh()->load('deposit.bank.user')));

        return $c;
    }

    /** Admin: apply a waiting correction now (the money or points are there again). */
    public function applyWaiting(WasteBankCorrection $correction, User $admin, string $note): WasteBankCorrection
    {
        $c = DB::transaction(function () use ($correction, $admin, $note) {
            $c = WasteBankCorrection::query()->lockForUpdate()->findOrFail($correction->id);
            if ($c->status !== CorrectionStatus::Waiting) {
                throw new ApiException('This correction is not waiting.', 409);
            }
            if (! empty($c->after['missing_price'])) {
                throw new ApiException('There is still no price for the new grade on that date. Add the price, then correct the item again.', 409);
            }
            $d = WasteBankDeposit::query()->lockForUpdate()->findOrFail($c->waste_bank_deposit_id);
            $bank = WasteBank::query()->lockForUpdate()->findOrFail($d->waste_bank_id);
            $this->banks->assertNotOwn($bank, $admin);
            $user = User::withTrashed()->findOrFail($bank->user_id);
            if (Money::isNegative((string) $c->value_change) && Money::cmp($bank->available(), Money::abs((string) $c->value_change)) < 0) {
                throw new ApiException("Only {$bank->available()} BDT is available. Dismiss the correction, or wait until the resident has enough.", 409);
            }
            if ($c->points_change < 0 && $user->rewardPointsBalance() < -$c->points_change) {
                throw new ApiException('The resident does not have enough points left. Dismiss the correction instead.', 409);
            }
            $c->forceFill(['status' => CorrectionStatus::Applied, 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => mb_substr($note, 0, 255)])->save();
            $this->applyCorrection($c, $bank, $user, $admin);

            return $c;
        });
        $this->notify->correction($c->load('deposit.bank.user'));

        return $c;
    }

    /** Admin: do not take the money back (the correction stays on record). */
    public function dismissWaiting(WasteBankCorrection $correction, User $admin, string $note): WasteBankCorrection
    {
        return DB::transaction(function () use ($correction, $admin, $note) {
            $c = WasteBankCorrection::query()->lockForUpdate()->findOrFail($correction->id);
            if ($c->status !== CorrectionStatus::Waiting) {
                throw new ApiException('This correction is not waiting.', 409);
            }
            $this->banks->assertNotOwn(WasteBank::query()->findOrFail($c->deposit->waste_bank_id), $admin);
            $c->forceFill(['status' => CorrectionStatus::Dismissed, 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => mb_substr($note, 0, 255)])->save();
            AuditLog::record('waste_bank_correction_dismissed', $c, null, ['note' => $note], $admin);

            return $c;
        });
    }

    /** Points of a deposit as they stand: the award plus applied corrections. */
    public function pointsNow(WasteBankDeposit $d): int
    {
        return (int) $d->points + (int) WasteBankCorrection::query()->where('waste_bank_deposit_id', $d->id)->where('status', CorrectionStatus::Applied->value)->sum('points_change');
    }

    /** Value of a deposit as it stands: the credit plus applied corrections. */
    public function valueNow(WasteBankDeposit $d): string
    {
        return Money::add((string) $d->total_value, ...WasteBankCorrection::query()->where('waste_bank_deposit_id', $d->id)
            ->where('status', CorrectionStatus::Applied->value)->pluck('value_change')->map(fn ($v) => (string) $v)->all());
    }

    // ------------------------------------------------------------------------------------------

    /** The Dhaka date the center received the material (completed_at when received_at is missing). */
    public function receivedOn(RecyclingSubmission $s): string
    {
        $at = $s->received_at ?? $s->completed_at ?? now();

        return CarbonImmutable::parse($at)->setTimezone($this->prices->timezone())->toDateString();
    }

    /** Copies every material that arrived: accepted kg, final grade, rejected kg and its reason. */
    private function buildLines(WasteBankDeposit $d, RecyclingSubmission $s): void
    {
        $items = RecyclingSubmissionItem::query()->where('recycling_submission_id', $s->id)->orderBy('position')->orderBy('id')->get();
        foreach ($items as $item) {
            if (bccomp((string) ($item->received_weight_kg ?? '0'), '0', 2) <= 0) {
                continue; // did not arrive
            }
            $line = new WasteBankDepositItem;
            $line->forceFill($this->rawState($item) + ['waste_bank_deposit_id' => $d->id, 'recycling_submission_item_id' => $item->id])->save();
        }
    }

    /** @return array<string, mixed> */
    private function rawState(RecyclingSubmissionItem $item): array
    {
        $rejected = (string) ($item->rejected_weight_kg ?? '0.00');

        return [
            'waste_category_id' => $item->waste_category_id,
            'waste_item_id' => $item->waste_item_id,
            'grade' => $item->grade?->value ?? MaterialGrade::Rejected->value,
            'accepted_weight_kg' => bcadd((string) ($item->accepted_weight_kg ?? '0'), '0', 2),
            'rejected_weight_kg' => bcadd($rejected, '0', 2),
            'rejected_reason' => bccomp($rejected, '0', 2) > 0 ? ($item->grade_reason?->value ? str_replace('_', ' ', $item->grade_reason->value).($item->grade_reason_text ? ': '.$item->grade_reason_text : '') : null) : null,
        ];
    }

    /**
     * Prices the lines and decides: rejected (nothing accepted), pending_price, pending_review or
     * credited. Inside a transaction with the deposit saved.
     *
     * @return array<string, mixed> what to tell people after the commit
     */
    private function settle(WasteBankDeposit $d): array
    {
        $lines = WasteBankDepositItem::query()->where('waste_bank_deposit_id', $d->id)->with(['category:id,name', 'item:id,name'])->lockForUpdate()->orderBy('id')->get();
        $accepted = Money::add(...$lines->map(fn ($l) => (string) $l->accepted_weight_kg)->all());
        $rejected = Money::add(...$lines->map(fn ($l) => (string) $l->rejected_weight_kg)->all());
        $d->forceFill(['total_weight_kg' => $accepted, 'rejected_weight_kg' => $rejected]);

        if (Money::isZero($accepted)) {
            $d->forceFill(['status' => DepositStatus::Rejected, 'reason' => 'Nothing was accepted, so there is no money for this submission.', 'total_value' => '0.00', 'points' => 0])->save();

            return [];
        }

        $missing = [];
        foreach ($lines as $line) {
            if (Money::isZero((string) $line->accepted_weight_kg)) {
                $line->forceFill(['price_per_kg' => null, 'material_price_id' => null, 'value' => '0.00', 'points_basis' => '0'])->save();

                continue;
            }
            $price = $this->prices->resolve((int) $line->waste_category_id, $line->waste_item_id ? (int) $line->waste_item_id : null, (int) $d->recycling_center_id, $line->grade, $d->received_on->toDateString());
            if (! $price) {
                $missing[] = ['material' => trim(($line->category?->name ?? 'Material').($line->item ? ' · '.$line->item->name : '')), 'grade' => $line->grade,
                    'waste_category_id' => $line->waste_category_id, 'waste_item_id' => $line->waste_item_id];
                $line->forceFill(['price_per_kg' => null, 'material_price_id' => null, 'value' => null])->save();

                continue;
            }
            $line->forceFill([
                'price_per_kg' => (string) $price->price_per_kg,
                'material_price_id' => $price->id,
                'value' => Money::lineValue((string) $line->accepted_weight_kg, (string) $price->price_per_kg),
                'points_basis' => $this->pointsBasis((string) $line->accepted_weight_kg, $line->grade),
            ])->save();
        }

        if ($missing) {
            $first = $d->status !== DepositStatus::PendingPrice || ! $d->missing_prices;
            $d->forceFill(['status' => DepositStatus::PendingPrice, 'missing_prices' => $missing, 'total_value' => '0.00', 'points' => 0])->save();

            return $first ? ['waiting' => 'price'] : [];
        }

        $total = Money::add(...$lines->map(fn ($l) => (string) $l->fresh()->value)->all());
        $points = $this->roundPoints($lines->map(fn ($l) => (string) $l->fresh()->points_basis)->all());
        $d->forceFill(['total_value' => $total, 'points' => $points, 'missing_prices' => null]);

        if (Money::cmp($total, Money::parse((string) config('ecocycle.waste_bank.review_above', '5000.00'))) > 0) {
            $d->forceFill(['status' => DepositStatus::PendingReview])->save();

            return ['waiting' => 'review'];
        }

        return $this->credit($d, null);
    }

    /** One deposit entry and one points award, linked to the deposit. @return array<string, mixed> */
    private function credit(WasteBankDeposit $d, ?User $by): array
    {
        $bank = WasteBank::query()->findOrFail($d->waste_bank_id);
        $tx = $this->banks->entry($bank, BankTransactionType::Deposit, LedgerDirection::Credit, (string) $d->total_value,
            "Recycling {$d->deposit_code}", ['reference_type' => 'deposit', 'reference_id' => $d->id, 'created_by' => $by?->id]);
        if ($d->points > 0 && ! Reward::query()->where('waste_bank_deposit_id', $d->id)->where('reward_type', RewardType::Recycling->value)->exists()) {
            $this->rewards->award(User::withTrashed()->findOrFail($bank->user_id), (int) $d->points, RewardType::Recycling, "Recycling {$d->deposit_code}", null, $d->id);
        }
        $d->forceFill(['status' => DepositStatus::Credited, 'waste_bank_transaction_id' => $tx->id, 'credited_at' => now()])->save();

        return ['credited' => true];
    }

    /** @param array<string, mixed> $after */
    private function afterCommit(?WasteBankDeposit $d, array $after): void
    {
        if (! $d || ! $after) {
            return;
        }
        $d->load(['bank.user', 'center']);
        if (! empty($after['credited'])) {
            $this->notify->depositCredited($d);
        } elseif (! empty($after['waiting'])) {
            $this->notify->depositWaiting($d, $after['waiting']);
        }
    }

    /** kg x points per kg x grade factor (kept to 4 decimals until the deposit is rounded down). */
    private function pointsBasis(string $kg, string $grade): string
    {
        $factor = (string) (config("ecocycle.waste_bank.points.grade_factor.{$grade}") ?? '0');

        return bcmul(bcmul($kg, (string) config('ecocycle.waste_bank.points.per_kg', '10'), 4), $factor, 4);
    }

    /** Add every line, then round down to a whole number. @param list<string> $bases */
    private function roundPoints(array $bases): int
    {
        $sum = array_reduce($bases, fn (string $s, string $b) => bcadd($s, $b, 4), '0');

        return (int) bcadd($sum, '0', 0); // bcadd at scale 0 cuts the decimals: a round down for positive numbers
    }

    /** The line as it stands now (after earlier applied corrections). @return array<string, mixed> */
    private function currentLine(WasteBankDeposit $d, RecyclingSubmissionItem $item, ?WasteBankDepositItem $line): array
    {
        $last = WasteBankCorrection::query()->where('waste_bank_deposit_id', $d->id)->where('recycling_submission_item_id', $item->id)
            ->where('status', CorrectionStatus::Applied->value)->orderByDesc('id')->first();
        if ($last) {
            return $last->after;
        }

        return $line ? [
            'grade' => $line->grade, 'accepted_weight_kg' => (string) $line->accepted_weight_kg, 'rejected_weight_kg' => (string) $line->rejected_weight_kg,
            'price_per_kg' => $line->price_per_kg !== null ? (string) $line->price_per_kg : null, 'value' => (string) ($line->value ?? '0.00'),
            'points_basis' => (string) $line->points_basis,
        ] : ['grade' => null, 'accepted_weight_kg' => '0.00', 'rejected_weight_kg' => '0.00', 'price_per_kg' => null, 'value' => '0.00', 'points_basis' => '0'];
    }

    /**
     * The corrected line, priced at the deposit's date: the line's own price if the grade did
     * not change, otherwise the price of the new grade on the same day. Null = no such price.
     *
     * @return array<string, mixed>|null
     */
    private function lineState(RecyclingSubmissionItem $item, WasteBankDeposit $d, ?WasteBankDepositItem $line): ?array
    {
        $raw = $this->rawState($item);
        if (Money::isZero($raw['accepted_weight_kg'])) {
            return $raw + ['price_per_kg' => null, 'material_price_id' => null, 'value' => '0.00', 'points_basis' => '0'];
        }
        $same = $line && $line->material_price_id && $line->grade === $raw['grade'] && (int) $line->waste_category_id === (int) $raw['waste_category_id']
            && (int) $line->waste_item_id === (int) $raw['waste_item_id'];
        $price = $same ? (string) $line->price_per_kg : null;
        $priceId = $same ? $line->material_price_id : null;
        if (! $same) {
            $p = $this->prices->resolve((int) $raw['waste_category_id'], $raw['waste_item_id'] ? (int) $raw['waste_item_id'] : null, (int) $d->recycling_center_id, $raw['grade'], $d->received_on->toDateString());
            if (! $p) {
                return null;
            }
            $price = (string) $p->price_per_kg;
            $priceId = $p->id;
        }

        return $raw + ['price_per_kg' => $price, 'material_price_id' => $priceId, 'value' => Money::lineValue($raw['accepted_weight_kg'], $price),
            'points_basis' => $this->pointsBasis($raw['accepted_weight_kg'], $raw['grade'])];
    }

    /** The deposit's total points if this one line had `$basis`. */
    private function pointsFor(WasteBankDeposit $d, int $itemId, string $basis): int
    {
        $bases = WasteBankDepositItem::query()->where('waste_bank_deposit_id', $d->id)->get()
            ->map(function (WasteBankDepositItem $l) use ($d, $itemId, $basis) {
                if ((int) $l->recycling_submission_item_id === $itemId) {
                    return $basis;
                }
                $last = WasteBankCorrection::query()->where('waste_bank_deposit_id', $d->id)->where('recycling_submission_item_id', $l->recycling_submission_item_id)
                    ->where('status', CorrectionStatus::Applied->value)->orderByDesc('id')->first();

                return (string) ($last?->after['points_basis'] ?? $l->points_basis);
            });
        if (! WasteBankDepositItem::query()->where('waste_bank_deposit_id', $d->id)->where('recycling_submission_item_id', $itemId)->exists()) {
            $bases->push($basis);
        }

        return $this->roundPoints($bases->all());
    }

    /** @param array<string, mixed> $before @param array<string, mixed> $after */
    private function saveCorrection(WasteBankDeposit $d, RecyclingSubmissionItem $item, User $admin, string $reason, array $before, array $after, string $value, int $points, CorrectionStatus $status, ?string $note): WasteBankCorrection
    {
        $c = new WasteBankCorrection;
        $c->forceFill([
            'waste_bank_deposit_id' => $d->id, 'recycling_submission_item_id' => $item->id, 'before' => $before, 'after' => $after,
            'value_change' => $value, 'points_change' => $points, 'status' => $status, 'reason' => mb_substr($reason, 0, 255),
            'corrected_by' => $admin->id, 'decision_note' => $note,
        ])->save();

        return $c;
    }

    private function applyCorrection(WasteBankCorrection $c, WasteBank $bank, User $user, User $by): void
    {
        $d = WasteBankDeposit::query()->findOrFail($c->waste_bank_deposit_id);
        $value = (string) $c->value_change;
        if (! Money::isZero($value)) {
            $tx = $this->banks->entry($bank, BankTransactionType::Adjustment, Money::isNegative($value) ? LedgerDirection::Debit : LedgerDirection::Credit,
                Money::abs($value), "Correction of {$d->deposit_code}: {$c->reason}", ['reference_type' => 'correction', 'reference_id' => $c->id, 'created_by' => $by->id]);
            $c->forceFill(['waste_bank_transaction_id' => $tx->id]);
        }
        if ($c->points_change > 0) {
            $c->forceFill(['reward_id' => $this->rewards->award($user, $c->points_change, RewardType::Adjustment, "Correction of {$d->deposit_code}")->id]);
        } elseif ($c->points_change < 0) {
            $c->forceFill(['reward_id' => $this->rewards->reverse($user, -$c->points_change, "Correction of {$d->deposit_code}")->id]);
        }
        $c->save();
    }

    private function code(): string
    {
        do {
            $code = 'WBD-'.strtoupper(substr(bin2hex(random_bytes(4)), 0, 7));
        } while (WasteBankDeposit::query()->where('deposit_code', $code)->exists());

        return $code;
    }

    /** Deposit lines with their calculation, for the detail pages. @return Collection<int, array<string, mixed>> */
    public function lines(WasteBankDeposit $d): Collection
    {
        return $d->items()->with(['category:id,name', 'item:id,name'])->get()->map(fn (WasteBankDepositItem $l) => [
            'id' => $l->id,
            'material' => trim(($l->category?->name ?? 'Material').($l->item ? ' · '.$l->item->name : '')),
            'grade' => $l->grade,
            'accepted_weight_kg' => (string) $l->accepted_weight_kg,
            'rejected_weight_kg' => (string) $l->rejected_weight_kg,
            'rejected_reason' => $l->rejected_reason,
            'price_per_kg' => $l->price_per_kg !== null ? (string) $l->price_per_kg : null,
            'value' => $l->value !== null ? (string) $l->value : null,
            'formula' => $l->price_per_kg !== null && ! Money::isZero((string) $l->accepted_weight_kg)
                ? "{$l->accepted_weight_kg} kg × {$l->price_per_kg} BDT = {$l->value} BDT" : null,
        ]);
    }
}
