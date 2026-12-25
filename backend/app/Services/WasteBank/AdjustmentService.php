<?php

namespace App\Services\WasteBank;

use App\Enums\BankTransactionType;
use App\Enums\DepositStatus;
use App\Enums\LedgerDirection;
use App\Enums\NotificationType;
use App\Enums\PermissionSlug;
use App\Enums\RewardType;
use App\Exceptions\ApiException;
use App\Models\Reward;
use App\Models\User;
use App\Models\WasteBank;
use App\Models\WasteBankAdjustment;
use App\Models\WasteBankDeposit;
use App\Models\WasteBankTransaction;
use App\Services\RewardService;
use App\Services\WasteBankService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * STEP 19: admin credits, debits and reversals. Every one needs a reason. Above
 * ecocycle.waste_bank.second_approval_above it waits for a second admin. Nobody approves their
 * own request, and nobody touches their own account. Reversing a deposit also marks it reversed
 * and takes its points back (when they are still there).
 */
class AdjustmentService
{
    public function __construct(
        private readonly WasteBankService $banks,
        private readonly RewardService $rewards,
    ) {}

    /** @param 'credit'|'debit'|'reversal' $kind */
    public function request(User $admin, WasteBank $bank, string $kind, ?string $amount, string $reason, ?WasteBankTransaction $target = null): WasteBankAdjustment
    {
        $this->banks->assertNotOwn($bank, $admin);
        if ($kind === 'reversal') {
            if (! $target || (int) $target->waste_bank_id !== (int) $bank->id) {
                throw new ApiException('Choose an entry of this account to reverse.', 422);
            }
            $this->assertReversible($target);
            $amount = (string) $target->amount;
        } else {
            $amount = Money::parse((string) $amount, 2, false, 8);
            if (Money::isZero($amount)) {
                throw new ApiException('The amount must be more than 0.', 422);
            }
        }

        $adj = DB::transaction(function () use ($admin, $bank, $kind, $amount, $reason, $target) {
            $a = new WasteBankAdjustment;
            $a->forceFill([
                'waste_bank_id' => $bank->id, 'kind' => $kind, 'amount' => $amount, 'target_transaction_id' => $target?->id,
                'reason' => mb_substr($reason, 0, 255), 'status' => 'pending', 'requested_by' => $admin->id,
            ])->save();
            if (! $this->needsSecond($amount)) {
                $this->apply($a, $admin);
            }

            return $a;
        });
        if ($adj->status === 'pending') {
            $this->notifyAdmins($adj, $admin);
        }

        return $adj->refresh();
    }

    public function approve(WasteBankAdjustment $adjustment, User $admin): WasteBankAdjustment
    {
        return DB::transaction(function () use ($adjustment, $admin) {
            $a = WasteBankAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            if ($a->status !== 'pending') {
                throw new ApiException('This adjustment is not waiting for approval.', 409);
            }
            if ((int) $a->requested_by === (int) $admin->id) {
                throw ApiException::forbidden('A second admin must approve this. You cannot approve your own request.');
            }
            $this->banks->assertNotOwn(WasteBank::query()->findOrFail($a->waste_bank_id), $admin);
            $this->apply($a, $admin);

            return $a->refresh();
        });
    }

    public function reject(WasteBankAdjustment $adjustment, User $admin, string $note): WasteBankAdjustment
    {
        return DB::transaction(function () use ($adjustment, $admin, $note) {
            $a = WasteBankAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            if ($a->status !== 'pending') {
                throw new ApiException('This adjustment is not waiting for approval.', 409);
            }
            $this->banks->assertNotOwn(WasteBank::query()->findOrFail($a->waste_bank_id), $admin);
            $a->forceFill(['status' => 'rejected', 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => mb_substr($note, 0, 255)])->save();

            return $a;
        });
    }

    public function needsSecond(string $amount): bool
    {
        return Money::cmp($amount, Money::parse((string) config('ecocycle.waste_bank.second_approval_above', '1000.00'))) > 0;
    }

    private function apply(WasteBankAdjustment $a, User $by): void
    {
        $bank = WasteBank::query()->findOrFail($a->waste_bank_id);
        $opts = ['reference_type' => 'adjustment', 'reference_id' => $a->id, 'created_by' => $by->id];
        $tx = match ($a->kind) {
            'credit' => $this->banks->entry($bank, BankTransactionType::Adjustment, LedgerDirection::Credit, (string) $a->amount, "Adjustment: {$a->reason}", $opts),
            'debit' => $this->banks->entry($bank, BankTransactionType::Adjustment, LedgerDirection::Debit, (string) $a->amount, "Adjustment: {$a->reason}", $opts),
            'reversal' => $this->reverseTarget($a, $by),
        };
        $a->forceFill(['status' => 'applied', 'decided_by' => $by->id, 'decided_at' => now(), 'waste_bank_transaction_id' => $tx->id])->save();
    }

    private function reverseTarget(WasteBankAdjustment $a, User $by): WasteBankTransaction
    {
        $target = WasteBankTransaction::query()->findOrFail($a->target_transaction_id);
        $this->assertReversible($target);
        $tx = $this->banks->reverse($target, $by, $a->reason, 'adjustment', $a->id);
        if ($target->reference_type === 'deposit' && ($d = WasteBankDeposit::query()->lockForUpdate()->find($target->reference_id))) {
            $d->forceFill(['status' => DepositStatus::Reversed, 'reason' => mb_substr('Reversed: '.$a->reason, 0, 255)])->save();
            $award = Reward::query()->where('waste_bank_deposit_id', $d->id)->where('reward_type', RewardType::Recycling->value)->first();
            $user = User::withTrashed()->findOrFail(WasteBank::query()->whereKey($d->waste_bank_id)->value('user_id'));
            $points = app(DepositService::class)->pointsNow($d);
            if ($award && $points > 0 && $user->rewardPointsBalance() >= $points
                && ! Reward::query()->where('waste_bank_deposit_id', $d->id)->where('reward_type', RewardType::Reversal->value)->exists()) {
                $this->rewards->reverse($user, $points, "Reversed {$d->deposit_code}", $d->id);
            }
        }

        return $tx;
    }

    private function assertReversible(WasteBankTransaction $t): void
    {
        if ($t->transaction_type === BankTransactionType::Reversal) {
            throw new ApiException('A reversal cannot be reversed. Make an adjustment instead.', 422);
        }
        if (in_array($t->reference_type, ['redemption', 'correction'], true)) {
            throw new ApiException($t->reference_type === 'redemption'
                ? 'A payout is not reversed here. Make a credit adjustment with the reason instead.'
                : 'A correction is changed by correcting the material again.', 422);
        }
        if (WasteBankTransaction::query()->where('reversed_transaction_id', $t->id)->exists()) {
            throw new ApiException('This entry was already reversed.', 409);
        }
    }

    private function notifyAdmins(WasteBankAdjustment $a, User $requester): void
    {
        User::query()->where('status', 'active')->whereKeyNot($requester->id)
            ->whereHas('roles.permissions', fn ($q) => $q->where('slug', PermissionSlug::WasteBankManage->value))->get()
            ->each(function (User $u) use ($a) {
                if ($u->appNotifications()->where('data->dedupe_key', "adjustment:{$a->id}")->exists() || (int) $u->id === (int) WasteBank::query()->whereKey($a->waste_bank_id)->value('user_id')) {
                    return;
                }
                $u->appNotifications()->create(['title' => "Second approval needed: {$a->amount} BDT", 'message' => ucfirst($a->kind).": {$a->reason}",
                    'type' => NotificationType::System, 'data' => ['event' => 'waste_bank_admin', 'dedupe_key' => "adjustment:{$a->id}", 'path' => '/admin/waste-bank?tab=adjustments']]);
            });
    }
}
