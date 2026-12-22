<?php

namespace Tests\Feature\Database;

use App\Enums\RedemptionStatus;
use App\Enums\RewardType;
use App\Enums\RoleSlug;
use App\Exceptions\ApiException;
use App\Models\Collection;
use App\Models\WasteBank;
use App\Services\RewardService;
use App\Services\WasteBankService;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

/** Waste bank and reward points: balances always equal the sum of their ledger. */
class LedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_waste_bank_balance_matches_its_ledger(): void
    {
        $banks = app(WasteBankService::class);
        $user = $this->userWithRole(RoleSlug::Resident);
        $collection = Collection::factory()->collected()->create();

        $banks->deposit($user, '81.25', 'Plastic pickup', $collection);
        $banks->deposit($user, 18.75);
        $last = $banks->withdraw($user, '50.10', 'Mobile top-up');

        $bank = $user->wasteBank()->first();
        $this->assertSame('49.90', $bank->current_balance);
        $this->assertSame('100.00', $bank->total_deposited);
        $this->assertSame('50.10', $bank->total_redeemed);
        $this->assertSame('49.90', $last->balance_after);
        $this->assertSame(3, $bank->transactions()->count());

        $ledger = $bank->transactions()->get()->reduce(
            fn ($sum, $t) => $t->direction->value === 'credit' ? bcadd($sum, $t->amount, 2) : bcsub($sum, $t->amount, 2), '0.00');
        $this->assertSame($bank->current_balance, $ledger);
        $this->assertTrue($bank->transactions()->where('collection_id', $collection->id)->exists());
    }

    public function test_overdrafts_and_invalid_amounts_are_rejected(): void
    {
        $banks = app(WasteBankService::class);
        $user = $this->userWithRole(RoleSlug::Resident);
        $banks->deposit($user, '10.00');

        try {
            $banks->withdraw($user, '10.01');
            $this->fail('Overdraft was allowed.');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status());
        }

        foreach (['-5', '0', '1.234', 'abc'] as $bad) {
            try {
                $banks->deposit($user, $bad);
                $this->fail("Amount {$bad} was accepted.");
            } catch (InvalidArgumentException) {
                // expected
            }
        }

        $this->assertSame('10.00', $user->wasteBank()->first()->current_balance);
        $this->assertSame(1, $user->wasteBank()->first()->transactions()->count());
    }

    public function test_balances_cannot_be_mass_assigned_and_ledger_rows_are_immutable(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $entry = app(WasteBankService::class)->deposit($user, '5.00');
        $bank = $user->wasteBank()->first();

        try {
            $bank->update(['current_balance' => '999999.00']);
            $this->fail('Balance was mass assignable.');
        } catch (MassAssignmentException) {
            $this->assertSame('5.00', $bank->fresh()->current_balance);
        }

        $this->expectException(LogicException::class);
        $entry->update(['amount' => '500.00']);
    }

    public function test_each_user_has_at_most_one_waste_bank(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $banks = app(WasteBankService::class);

        $this->assertTrue($banks->accountFor($user)->is($banks->accountFor($user)));
        $this->assertSame(1, WasteBank::where('user_id', $user->id)->count());
    }

    public function test_reward_points_are_earned_and_redeemed_through_the_ledger(): void
    {
        $rewards = app(RewardService::class);
        $user = $this->userWithRole(RoleSlug::Resident);
        $collection = Collection::factory()->collected()->create();

        $rewards->award($user, 125, RewardType::Collection, 'Pickup', $collection);
        $rewards->award($user, 30, RewardType::CleanupEvent);
        $redemption = $rewards->redeem($user, 100, 'Mobile recharge 100 BDT');

        $this->assertSame(55, $user->rewardPointsBalance());
        $this->assertSame(RedemptionStatus::Pending, $redemption->status);
        $this->assertSame('debit', $redemption->reward->transaction_type->value);
        $this->assertSame(100, $redemption->reward->points);
        $this->assertTrue($collection->rewards()->exists());
    }

    public function test_redeeming_more_points_than_the_balance_is_rejected(): void
    {
        $rewards = app(RewardService::class);
        $user = $this->userWithRole(RoleSlug::Resident);
        $rewards->award($user, 40, RewardType::Collection);

        try {
            $rewards->redeem($user, 41, 'Too much');
            $this->fail('Overspend was allowed.');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status());
        }

        $this->assertSame(40, $user->rewardPointsBalance());
        $this->assertSame(0, $user->rewardRedemptions()->count());
    }
}
