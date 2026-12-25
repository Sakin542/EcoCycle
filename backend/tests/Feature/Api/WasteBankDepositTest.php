<?php

namespace Tests\Feature\Api;

use App\Enums\CorrectionStatus;
use App\Enums\DepositStatus;
use App\Enums\RewardType;
use App\Enums\RoleSlug;
use App\Events\RecyclingSubmissionCompleted;
use App\Models\RecyclingSubmissionItem;
use App\Models\Reward;
use App\Models\WasteBankDeposit;
use App\Models\WasteBankTransaction;
use App\Services\Recycling\SubmissionReceivingService;
use App\Services\RewardService;
use App\Services\WasteBankService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\WasteBankFixtures;
use Tests\TestCase;

/** STEP 19 Part B: deposits, points and corrections. */
class WasteBankDepositTest extends TestCase
{
    use RefreshDatabase, WasteBankFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWasteBank();
    }

    public function test_known_numbers_round_each_line_half_up_and_points_round_down(): void
    {
        $this->standardPrices();
        $s = $this->completed([[$this->plastic, '1.33', '0.00', 'B'], [$this->paper, '2.50', '0.50', 'C']]);

        $d = $this->deposits()->createFor($s->id);

        // 1.33 x 7.75 = 10.3075 -> 10.31; 2.50 x 12.00 = 30.00; total 40.31.
        $this->assertSame(DepositStatus::Credited, $d->status);
        $this->assertSame('40.31', (string) $d->total_value);
        $this->assertSame(['10.31', '30.00'], $d->items()->pluck('value')->map(fn ($v) => (string) $v)->all());
        $this->assertSame('3.83', (string) $d->total_weight_kg);
        $this->assertSame('0.50', (string) $d->rejected_weight_kg);
        // Points: 1.33 x 10 x 1.0 = 13.3, plus 2.50 x 10 x 0.5 = 12.5; 25.8 -> 25.
        $this->assertSame(25, $d->points);

        $bank = $this->resident->wasteBank()->first();
        $this->assertSame('40.31', (string) $bank->current_balance);
        $this->assertSame('40.31', (string) $bank->total_deposited);
        $entry = WasteBankTransaction::query()->where('reference_type', 'deposit')->where('reference_id', $d->id)->sole();
        $this->assertSame('40.31', (string) $entry->amount);
        $this->assertSame(25, $this->resident->rewardPointsBalance());
        $this->assertSame(RewardType::Recycling, Reward::query()->where('waste_bank_deposit_id', $d->id)->sole()->reward_type);
        $this->assertTrue($this->resident->appNotifications()->where('data->dedupe_key', "deposit:{$d->id}:credited")->exists());
    }

    public function test_each_grade_has_its_own_price_and_rejected_weight_has_no_value(): void
    {
        $this->standardPrices();
        $s = $this->completed([
            [$this->plastic, '2.00', '0.00', 'A'],   // 18.00, 24 pts
            [$this->plastic, '2.00', '1.00', 'B'],   // 15.50, 20 pts (1 kg rejected)
            [$this->plastic, '2.00', '0.00', 'C'],   // 10.00, 10 pts
            [$this->paper, '0.00', '3.00', 'rejected'], // 0, 0 pts
        ]);
        $d = $this->deposits()->createFor($s->id);

        $this->assertSame('43.50', (string) $d->total_value);
        $this->assertSame(54, $d->points);
        $this->assertSame('4.00', (string) $d->rejected_weight_kg);
        $rejected = $d->items()->where('grade', 'rejected')->sole();
        $this->assertSame('0.00', (string) $rejected->value);
        $this->assertNull($rejected->price_per_kg);
        $this->assertSame('dirty', $rejected->rejected_reason);
    }

    public function test_nothing_accepted_creates_no_money_entry(): void
    {
        $this->standardPrices();
        $s = $this->completed([[$this->plastic, '0.00', '4.00', 'rejected']]);
        $d = $this->deposits()->createFor($s->id);

        $this->assertSame(DepositStatus::Rejected, $d->status);
        $this->assertSame(0, WasteBankTransaction::count());
        $this->assertSame(0, Reward::count());
    }

    public function test_a_missing_price_waits_never_credits_zero_or_a_part_and_a_new_price_pays_it(): void
    {
        $this->price($this->plastic, 'B', '7.75'); // no paper price
        $s = $this->completed([[$this->plastic, '2.00', '0.00', 'B'], [$this->paper, '1.00', '0.00', 'B']]);
        $d = $this->deposits()->createFor($s->id);

        $this->assertSame(DepositStatus::PendingPrice, $d->status);
        $this->assertSame(0, WasteBankTransaction::count());
        $this->assertSame('Paper', $d->missing_prices[0]['material']);
        $this->assertTrue($this->admin->appNotifications()->where('data->dedupe_key', "deposit:{$d->id}:admin:price")->exists());

        // A price added for that date: the listener calculates the deposit again.
        $this->price($this->paper, 'B', '12.50', '2027-01-03');
        $d->refresh();
        $this->assertSame(DepositStatus::Credited, $d->status);
        $this->assertSame('28.00', (string) $d->total_value); // 15.50 + 12.50
        $this->assertSame(1, WasteBankTransaction::count());
    }

    public function test_the_price_of_the_day_received_in_dhaka_is_used(): void
    {
        $this->price($this->plastic, 'B', '7.00', '2027-01-01');
        $this->price($this->plastic, 'B', '8.00', '2027-01-05');
        // 23:30 in Dhaka on the 4th is 17:30 UTC: still the 4th, so 7.00.
        $s = $this->completed([[$this->plastic, '1.00', '0.00', 'B']], null, '2027-01-04 23:30');
        $this->assertSame('7.00', (string) $this->deposits()->createFor($s->id)->total_value);
        $s2 = $this->completed([[$this->plastic, '1.00', '0.00', 'B']], null, '2027-01-05 00:10');
        $this->assertSame('8.00', (string) $this->deposits()->createFor($s2->id)->total_value);
    }

    public function test_a_large_total_waits_for_an_admin_who_is_not_the_owner(): void
    {
        $this->price($this->plastic, 'A', '100.00');
        $s = $this->completed([[$this->plastic, '50.01', '0.00', 'A']]); // 5001.00
        $d = $this->deposits()->createFor($s->id);
        $this->assertSame(DepositStatus::PendingReview, $d->status);
        $this->assertSame(0, WasteBankTransaction::count());

        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/deposits/{$d->id}/approve")->assertOk()->assertJsonPath('data.status', 'credited');
        $this->assertSame('5001.00', (string) $this->resident->wasteBank()->first()->current_balance);
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/deposits/{$d->id}/approve")->assertStatus(409);

        // An admin's own deposit: they cannot approve it.
        $s2 = $this->completed([[$this->plastic, '60.00', '0.00', 'A']], $this->admin);
        $d2 = $this->deposits()->createFor($s2->id);
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/deposits/{$d2->id}/approve")->assertForbidden();
        $this->as($this->admin2)->postJson("/api/v1/admin/waste-bank/deposits/{$d2->id}/reject", ['reason' => 'Scale was wrong'])->assertOk()->assertJsonPath('data.status', 'rejected');
    }

    public function test_the_event_twice_and_a_retry_make_one_deposit_one_entry_one_award(): void
    {
        $this->standardPrices();
        $s = $this->completed([[$this->plastic, '2.00', '0.00', 'B']]);

        RecyclingSubmissionCompleted::dispatch($s->id); // queue is sync in tests
        RecyclingSubmissionCompleted::dispatch($s->id);
        $this->deposits()->createFor($s->id);

        $this->assertSame(1, WasteBankDeposit::count());
        $this->assertSame(1, WasteBankTransaction::count());
        $this->assertSame(1, Reward::count());
        $this->assertSame('15.50', (string) $this->resident->wasteBank()->first()->current_balance);
    }

    public function test_the_database_refuses_a_second_deposit_for_one_submission(): void
    {
        $this->standardPrices();
        $s = $this->completed([[$this->plastic, '2.00', '0.00', 'B']]);
        $d = $this->deposits()->createFor($s->id);

        $this->expectException(UniqueConstraintViolationException::class);
        $copy = new WasteBankDeposit;
        $copy->forceFill(['deposit_code' => 'WBD-DUP', 'waste_bank_id' => $d->waste_bank_id, 'recycling_submission_id' => $s->id,
            'recycling_center_id' => $this->center->id, 'received_on' => '2027-01-04', 'status' => 'credited'])->save();
    }

    public function test_the_hourly_command_starts_from_the_configured_date_and_twice_changes_nothing(): void
    {
        $this->standardPrices();
        config(['ecocycle.waste_bank.deposits_from' => '2027-01-03']);
        $old = $this->completed([[$this->plastic, '2.00', '0.00', 'B']], null, '2027-01-02 10:00');
        $new = $this->completed([[$this->plastic, '1.00', '0.00', 'A']], null, '2027-01-03 10:00');

        Artisan::call('ecocycle:waste-bank-deposits');
        Artisan::call('ecocycle:waste-bank-deposits');

        $this->assertNull($old->deposit()->first());
        $this->assertSame('9.00', (string) $new->deposit()->first()->total_value);
        $this->assertSame(1, WasteBankTransaction::count());

        config(['ecocycle.waste_bank.deposits_from' => null]);
        $later = $this->completed([[$this->plastic, '1.00', '0.00', 'A']]);
        Artisan::call('ecocycle:waste-bank-deposits');
        $this->assertNull($later->deposit()->first());
        $this->assertNull($this->deposits()->createFor($later->id));
    }

    public function test_the_ai_suggested_grade_and_the_residents_estimate_are_ignored(): void
    {
        $this->standardPrices();
        $s = $this->completed([[$this->plastic, '2.00', '0.00', 'C', ['ai_suggested_grade' => 'A', 'ai_confidence' => '0.9900', 'estimated_quantity' => '50.00', 'estimated_unit' => 'kg']]]);

        $d = $this->deposits()->createFor($s->id);

        $this->assertSame('10.00', (string) $d->total_value); // 2 x 5.00 (grade C), not 9.00 (A) and not 50 kg
        $this->assertSame('C', $d->items()->sole()->grade);
    }

    public function test_corrections_up_and_down_add_one_adjustment_each_and_never_change_the_old_entry(): void
    {
        $this->standardPrices();
        $s = $this->completed([[$this->plastic, '2.00', '0.00', 'B']]); // 15.50, 20 pts
        $d = $this->deposits()->createFor($s->id);
        $item = RecyclingSubmissionItem::query()->where('recycling_submission_id', $s->id)->sole();
        $receiving = app(SubmissionReceivingService::class);

        // Up: 3 kg grade A at the deposit date's A price (9.00) = 27.00; +11.50; points 36 (+16).
        $receiving->correct($item, $this->admin, ['received_weight_kg' => 3, 'accepted_weight_kg' => 3, 'rejected_weight_kg' => 0, 'grade' => 'A', 'reason' => 'Second bag found']);
        $c1 = $d->corrections()->sole();
        $this->assertSame(CorrectionStatus::Applied, $c1->status);
        $this->assertSame('11.50', (string) $c1->value_change);
        $this->assertSame(16, $c1->points_change);
        $this->assertSame('correction', $c1->transaction->reference_type);

        // Down: 1 kg grade A = 9.00; -18.00; points 12 (-24).
        $receiving->correct($item->refresh(), $this->admin, ['received_weight_kg' => 1, 'accepted_weight_kg' => 1, 'rejected_weight_kg' => 0, 'reason' => 'Weighed twice by mistake']);
        $c2 = $d->corrections()->reorder('id', 'desc')->first();
        $this->assertSame('-18.00', (string) $c2->value_change);
        $this->assertSame(-24, $c2->points_change);

        $bank = $this->resident->wasteBank()->first();
        $this->assertSame('9.00', (string) $bank->current_balance);
        $this->assertSame('9.00', (string) $bank->total_deposited);
        $this->assertSame('15.50', (string) $d->transaction->fresh()->amount); // original entry untouched
        $this->assertSame('15.50', (string) $d->fresh()->total_value);
        $this->assertSame('9.00', $this->deposits()->valueNow($d->fresh()));
        $this->assertSame(12, $this->resident->rewardPointsBalance());
        $this->assertSame(12, app(RewardService::class)->earned($this->resident)); // reversal lowers "earned"
        $this->assertSame(3, WasteBankTransaction::count());
    }

    public function test_a_correction_when_the_money_was_spent_waits_and_the_balance_never_goes_negative(): void
    {
        $this->standardPrices();
        $s = $this->completed([[$this->plastic, '10.00', '0.00', 'B']]); // 77.50
        $d = $this->deposits()->createFor($s->id);
        app(WasteBankService::class)->withdraw($this->resident, '70.00', 'Paid out');
        $item = RecyclingSubmissionItem::query()->where('recycling_submission_id', $s->id)->sole();

        app(SubmissionReceivingService::class)->correct($item, $this->admin, ['received_weight_kg' => 1, 'accepted_weight_kg' => 1, 'rejected_weight_kg' => 0, 'reason' => 'Scale error']);

        $c = $d->corrections()->sole();
        $this->assertSame(CorrectionStatus::Waiting, $c->status);
        $this->assertSame('-69.75', (string) $c->value_change);
        $this->assertSame('7.50', (string) $this->resident->wasteBank()->first()->current_balance);
        $this->assertTrue($this->admin->appNotifications()->where('data->dedupe_key', "correction:{$c->id}:admin")->exists());

        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/corrections/{$c->id}/apply", ['reason' => 'Take it back'])->assertStatus(409);
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/corrections/{$c->id}/dismiss", ['reason' => 'Our scale, our loss'])
            ->assertOk()->assertJsonPath('data.status', 'dismissed');
        $this->assertSame('7.50', (string) $this->resident->wasteBank()->first()->current_balance);
    }

    public function test_the_real_step_18_flow_creates_the_deposit_once(): void
    {
        $this->standardPrices();
        $s = $this->completed([[$this->plastic, '2.00', '0.00', 'B']], null, '2027-01-04 10:00', ['status' => 'received', 'completed_at' => null]);
        app(SubmissionReceivingService::class)->complete($s, $this->manager);
        app(SubmissionReceivingService::class)->complete($s->fresh(), $this->manager); // double click

        $this->assertSame(1, WasteBankDeposit::count());
        $this->assertSame('15.50', (string) $this->resident->wasteBank()->first()->current_balance);
    }

    public function test_residents_see_only_their_own_deposits_and_the_calculation(): void
    {
        $this->standardPrices();
        $d = $this->deposits()->createFor($this->completed([[$this->plastic, '1.33', '0.00', 'B'], [$this->paper, '1.00', '0.50', 'C']])->id);

        $this->as($this->resident)->getJson("/api/v1/waste-bank/deposits/{$d->id}")->assertOk()
            ->assertJsonPath('data.lines.0.formula', '1.33 kg × 7.75 BDT = 10.31 BDT')
            ->assertJsonPath('data.lines.1.rejected_weight_kg', '0.50')
            ->assertJsonPath('data.total_value', '22.31');
        $other = $this->userWithRole(RoleSlug::Resident);
        $this->as($other)->getJson("/api/v1/waste-bank/deposits/{$d->id}")->assertNotFound();
        $this->as($this->manager)->getJson("/api/v1/waste-bank/deposits/{$d->id}")->assertForbidden();

        $summary = $this->as($this->resident)->getJson('/api/v1/waste-bank')->assertOk()->json('data');
        $this->assertSame('22.31', $summary['account']['available_balance']);
        $this->assertSame('0.00', $summary['account']['held_balance']);
        $this->assertSame('Deposit', $summary['latest'][0]['type_label']);
        $this->assertSame($d->deposit_code, $summary['latest'][0]['code']);

        $csv = $this->as($this->resident)->get('/api/v1/waste-bank/transactions/export')->assertOk()->getContent();
        $this->assertStringContainsString($d->deposit_code, $csv);
        $this->as($this->resident)->getJson('/api/v1/waste-bank/transactions?search='.$d->deposit_code)->assertOk()->assertJsonCount(1, 'data');
        $this->as($this->resident)->getJson('/api/v1/waste-bank/transactions?type=withdrawal')->assertOk()->assertJsonCount(0, 'data');
    }
}
