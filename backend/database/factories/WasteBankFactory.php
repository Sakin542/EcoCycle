<?php

namespace Database\Factories;

use App\Enums\RecordStatus;
use App\Models\User;
use App\Models\WasteBank;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An empty account. Give it money through WasteBankService (never by setting
 * balances here), so the ledger and the cached balance agree.
 *
 * @extends Factory<WasteBank>
 */
class WasteBankFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'current_balance' => '0.00',
            'total_deposited' => '0.00',
            'total_redeemed' => '0.00',
            'status' => RecordStatus::Active,
        ];
    }
}
