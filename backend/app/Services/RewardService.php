<?php

namespace App\Services;

use App\Enums\LedgerDirection;
use App\Enums\RedemptionStatus;
use App\Enums\RewardStatus;
use App\Enums\RewardType;
use App\Exceptions\ApiException;
use App\Models\Collection;
use App\Models\Reward;
use App\Models\RewardRedemption;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The points ledger. Points are credited and debited as `rewards` rows;
 * the balance is always computed from the ledger (User::rewardPointsBalance).
 */
class RewardService
{
    /**
     * Credits points. STEP 19: `$depositId` links the award to a waste bank deposit; the database
     * allows one award per deposit and type, so a retry never gives points twice.
     */
    public function award(User $user, int $points, RewardType $type, ?string $description = null, ?Collection $collection = null, ?int $depositId = null): Reward
    {
        if ($points <= 0) {
            throw new InvalidArgumentException('Points must be positive.');
        }

        return $this->entry($user, $points, $type, LedgerDirection::Credit, $description, $collection, $depositId);
    }

    /**
     * STEP 19: takes points back after a correction or a reversed deposit. A `reversal` debit,
     * not a redemption: "earned" (credits minus reversals) and the level go down with it, and it
     * never counts as spent. Fails when the points are no longer there (the caller decides).
     */
    public function reverse(User $user, int $points, string $description, ?int $depositId = null): Reward
    {
        if ($points <= 0) {
            throw new InvalidArgumentException('Points must be positive.');
        }

        return DB::transaction(function () use ($user, $points, $description, $depositId) {
            User::whereKey($user->id)->lockForUpdate()->first();
            if ($user->rewardPointsBalance() < $points) {
                throw new ApiException('Not enough reward points to take back.', 422);
            }

            return $this->entry($user, $points, RewardType::Reversal, LedgerDirection::Debit, $description, null, $depositId);
        });
    }

    /** Points earned for the Rewards page and levels: credits minus reversals (spending does not lower it). */
    public function earned(User $user): int
    {
        $approved = Reward::query()->where('user_id', $user->id)->where('status', RewardStatus::Approved->value);
        $credits = (int) (clone $approved)->where('transaction_type', LedgerDirection::Credit->value)->sum('points');
        $reversals = (int) (clone $approved)->where('transaction_type', LedgerDirection::Debit->value)->where('reward_type', RewardType::Reversal->value)->sum('points');

        return max(0, $credits - $reversals);
    }

    /**
     * Spends points: writes the debit and the redemption together. The user's
     * row is locked so two concurrent redemptions cannot overspend.
     */
    public function redeem(User $user, int $points, string $redeemedFor): RewardRedemption
    {
        if ($points <= 0) {
            throw new InvalidArgumentException('Points must be positive.');
        }

        return DB::transaction(function () use ($user, $points, $redeemedFor) {
            User::whereKey($user->id)->lockForUpdate()->first();

            if ($user->rewardPointsBalance() < $points) {
                throw new ApiException('Not enough reward points.', 422);
            }

            $debit = $this->entry($user, $points, RewardType::Redemption, LedgerDirection::Debit, "Redeemed: {$redeemedFor}");

            $redemption = new RewardRedemption;
            $redemption->forceFill([
                'user_id' => $user->id,
                'reward_id' => $debit->id,
                'points' => $points,
                'redeemed_for' => $redeemedFor,
                'status' => RedemptionStatus::Pending,
                'requested_at' => now(),
            ])->save();

            return $redemption;
        });
    }

    private function entry(User $user, int $points, RewardType $type, LedgerDirection $direction, ?string $description, ?Collection $collection = null, ?int $depositId = null): Reward
    {
        $reward = new Reward;
        $reward->forceFill([
            'user_id' => $user->id,
            'collection_id' => $collection?->id,
            'waste_bank_deposit_id' => $depositId,
            'reward_type' => $type,
            'points' => $points,
            'description' => $description,
            'transaction_type' => $direction,
            'status' => RewardStatus::Approved,
            'awarded_at' => now(),
        ])->save();

        return $reward;
    }
}
