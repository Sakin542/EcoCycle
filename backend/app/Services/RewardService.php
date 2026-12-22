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
    public function award(User $user, int $points, RewardType $type, ?string $description = null, ?Collection $collection = null): Reward
    {
        if ($points <= 0) {
            throw new InvalidArgumentException('Points must be positive.');
        }

        return $this->entry($user, $points, $type, LedgerDirection::Credit, $description, $collection);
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

    private function entry(User $user, int $points, RewardType $type, LedgerDirection $direction, ?string $description, ?Collection $collection = null): Reward
    {
        $reward = new Reward;
        $reward->forceFill([
            'user_id' => $user->id,
            'collection_id' => $collection?->id,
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
