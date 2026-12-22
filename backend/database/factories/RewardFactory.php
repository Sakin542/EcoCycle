<?php

namespace Database\Factories;

use App\Enums\LedgerDirection;
use App\Enums\RewardStatus;
use App\Enums\RewardType;
use App\Models\Reward;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Reward> */
class RewardFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'collection_id' => null,
            'reward_type' => RewardType::Collection,
            'points' => fake()->numberBetween(10, 200),
            'description' => 'Points for a completed pickup',
            'transaction_type' => LedgerDirection::Credit,
            'status' => RewardStatus::Approved,
            'awarded_at' => fake()->dateTimeBetween('-60 days'),
        ];
    }

    public function debit(): static
    {
        return $this->state(fn () => ['transaction_type' => LedgerDirection::Debit, 'reward_type' => RewardType::Redemption]);
    }
}
