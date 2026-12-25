<?php

namespace Tests\Feature\Api;

use App\Enums\DepositStatus;
use App\Enums\RecordStatus;
use App\Exceptions\ApiException;
use App\Models\WasteBank;
use App\Models\WasteBankTransaction;
use App\Services\RewardService;
use App\Services\WasteBankService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\WasteBankFixtures;
use Tests\TestCase;

/** STEP 19 Part B: balance = ledger, holds, reversals, freezing, second approval and the daily check. */
class WasteBankLedgerTest extends TestCase
{
    use RefreshDatabase, WasteBankFixtures;

    private WasteBankService $banks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWasteBank();
        $this->banks = app(WasteBankService::class);
    }

    private function bank(): WasteBank
    {
        return $this->resident->wasteBank()->first()->refresh();
    }

    private function ledgerSum(WasteBank $b): string
    {
        return WasteBankTransaction::query()->where('waste_bank_id', $b->id)->get()
            ->reduce(fn ($s, $t) => $t->direction->value === 'credit' ? bcadd($s, $t->amount, 2) : bcsub($s, $t->amount, 2), '0.00');
    }

    public function test_hold_lowers_the_available_amount_and_spending_uses_only_that(): void
    {
        $this->banks->deposit($this->resident, '300.00');
        DB::transaction(fn () => $this->banks->hold($this->bank(), '200.00'));

        $b = $this->bank();
        $this->assertSame('300.00', (string) $b->current_balance);
        $this->assertSame('200.00', (string) $b->held_balance);
        $this->assertSame('100.00', $b->available());
        try {
            $this->banks->withdraw($this->resident, '100.01');
            $this->fail('Spent money that is on hold.');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status());
        }
        try {
            DB::transaction(fn () => $this->banks->hold($this->bank(), '100.01'));
            $this->fail('Held more than the available amount.');
        } catch (ApiException) {
        }
        // Paying the hold lowers it and writes one withdrawal, together.
        DB::transaction(fn () => $this->banks->payHeld($this->bank(), '200.00', 'Payout', ['reference_id' => 1]));
        $b = $this->bank();
        $this->assertSame('100.00', (string) $b->current_balance);
        $this->assertSame('0.00', (string) $b->held_balance);
        $this->assertSame('200.00', (string) $b->total_redeemed);
        $this->assertSame((string) $b->current_balance, $this->ledgerSum($b));
    }

    public function test_an_entry_is_reversed_once_and_a_reversed_deposit_lowers_total_deposited_not_redeemed(): void
    {
        $this->standardPrices();
        $d = $this->deposits()->createFor($this->completed([[$this->plastic, '2.00', '0.00', 'A']])->id); // 18.00, 24 pts
        $entry = $d->transaction;

        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/accounts/{$this->bank()->id}/adjustments", ['kind' => 'reversal', 'transaction_id' => $entry->id, 'reason' => 'Fake submission'])
            ->assertCreated()->assertJsonPath('data.status', 'applied');
        $b = $this->bank();
        $this->assertSame('0.00', (string) $b->current_balance);
        $this->assertSame('0.00', (string) $b->total_deposited);
        $this->assertSame('0.00', (string) $b->total_redeemed);
        $this->assertSame(DepositStatus::Reversed, $d->fresh()->status);
        $this->assertSame(0, $this->resident->rewardPointsBalance());
        $this->assertSame(0, app(RewardService::class)->earned($this->resident));

        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/accounts/{$b->id}/adjustments", ['kind' => 'reversal', 'transaction_id' => $entry->id, 'reason' => 'Again'])->assertStatus(409);
        $reversal = WasteBankTransaction::query()->where('reversed_transaction_id', $entry->id)->sole();
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/accounts/{$b->id}/adjustments", ['kind' => 'reversal', 'transaction_id' => $reversal->id, 'reason' => 'Undo'])->assertStatus(422);
        $this->assertSame('0.00', $this->ledgerSum($b));
    }

    public function test_a_reversal_never_makes_the_balance_negative(): void
    {
        $this->standardPrices();
        $d = $this->deposits()->createFor($this->completed([[$this->plastic, '2.00', '0.00', 'A']])->id); // 18.00
        $this->banks->withdraw($this->resident, '10.00');
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/accounts/{$this->bank()->id}/adjustments", ['kind' => 'reversal', 'transaction_id' => $d->waste_bank_transaction_id, 'reason' => 'Fake'])
            ->assertStatus(422);
        $this->assertSame('8.00', (string) $this->bank()->current_balance);
    }

    public function test_a_frozen_account_receives_deposits_but_cannot_pay_out_and_an_inactive_one_refuses_everything(): void
    {
        $this->standardPrices();
        $this->banks->deposit($this->resident, '200.00');
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/accounts/{$this->bank()->id}/freeze", ['reason' => 'Checking identity'])->assertOk()->assertJsonPath('data.frozen', true);

        $this->deposits()->createFor($this->completed([[$this->plastic, '2.00', '0.00', 'A']])->id);
        $this->assertSame('218.00', (string) $this->bank()->current_balance);
        $this->expectExceptionOnHoldOf($this->bank(), '100.00', 403);
        try {
            $this->banks->withdraw($this->resident, '1.00');
            $this->fail('A frozen account paid out.');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->status());
        }

        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/accounts/{$this->bank()->id}/unfreeze", ['reason' => 'Identity confirmed'])->assertOk()->assertJsonPath('data.frozen', false);
        $this->bank()->forceFill(['status' => RecordStatus::Suspended])->save();
        foreach ([fn () => $this->banks->deposit($this->resident, '1.00'), fn () => $this->banks->withdraw($this->resident, '1.00')] as $call) {
            try {
                $call();
                $this->fail('An inactive account accepted a change.');
            } catch (ApiException $e) {
                $this->assertSame(403, $e->status());
            }
        }
    }

    private function expectExceptionOnHoldOf(WasteBank $b, string $amount, int $status): void
    {
        try {
            DB::transaction(fn () => $this->banks->hold($b, $amount));
            $this->fail('Held money on a frozen account.');
        } catch (ApiException $e) {
            $this->assertSame($status, $e->status());
        }
    }

    public function test_large_adjustments_need_a_second_admin_and_nobody_touches_their_own_account(): void
    {
        $bank = $this->banks->accountFor($this->resident);
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/accounts/{$bank->id}/adjustments", ['kind' => 'credit', 'amount' => '50.00'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/accounts/{$bank->id}/adjustments", ['kind' => 'credit', 'amount' => '1000.00', 'reason' => 'Paper drive bonus'])
            ->assertCreated()->assertJsonPath('data.status', 'applied');
        $id = $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/accounts/{$bank->id}/adjustments", ['kind' => 'credit', 'amount' => '1000.01', 'reason' => 'Large bonus'])
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertSame('1000.00', (string) $this->bank()->current_balance);
        $this->assertTrue($this->admin2->appNotifications()->where('data->dedupe_key', "adjustment:{$id}")->exists());

        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/adjustments/{$id}/approve")->assertForbidden();
        $this->as($this->admin2)->postJson("/api/v1/admin/waste-bank/adjustments/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'applied');
        $this->assertSame('2000.01', (string) $this->bank()->current_balance);
        $this->assertSame('0.00', (string) $this->bank()->total_deposited); // admin adjustments are not deposits

        $own = $this->banks->accountFor($this->admin);
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/accounts/{$own->id}/adjustments", ['kind' => 'credit', 'amount' => '5.00', 'reason' => 'Mine'])->assertForbidden();
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/accounts/{$own->id}/freeze", ['reason' => 'Mine'])->assertForbidden();
        $this->as($this->resident)->getJson('/api/v1/admin/waste-bank')->assertForbidden();
    }

    public function test_the_check_command_finds_a_wrong_balance_and_never_repairs_it(): void
    {
        $this->standardPrices();
        $this->deposits()->createFor($this->completed([[$this->plastic, '2.00', '0.00', 'A']])->id);
        $this->assertSame(0, Artisan::call('ecocycle:check-waste-bank'));

        DB::table('waste_banks')->where('id', $this->bank()->id)->update(['current_balance' => '99.00']);
        $this->assertSame(1, Artisan::call('ecocycle:check-waste-bank'));
        $this->assertStringContainsString('the ledger adds up to 18.00', Artisan::output());
        $this->assertSame('99.00', (string) $this->bank()->current_balance);
        $this->assertTrue($this->admin->appNotifications()->where('data->event', 'waste_bank_admin')->where('title', 'like', '%difference%')->exists());
        $this->as($this->admin)->getJson('/api/v1/admin/waste-bank/check')->assertOk()->assertJsonCount(1, 'data.problems');
    }

    public function test_existing_ledger_tests_still_hold_balance_equals_entries(): void
    {
        $this->banks->deposit($this->resident, '81.25');
        $this->banks->withdraw($this->resident, '50.10');
        $b = $this->bank();
        $this->assertSame('31.15', (string) $b->current_balance);
        $this->assertSame((string) $b->current_balance, $this->ledgerSum($b));
        $this->assertNotNull($b->account_code);
    }
}
