<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Models\AuditLog;
use App\Models\Notification as AppNotification;
use App\Models\RecyclingCenter;
use App\Models\Role;
use App\Models\WasteBank;
use App\Models\WasteBankRedemption;
use App\Models\WasteBankTransaction;
use App\Notifications\RedemptionPaidMail;
use App\Services\WasteBankService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\WasteBankFixtures;
use Tests\TestCase;

/** STEP 19 Part C: payouts. */
class WasteBankRedemptionTest extends TestCase
{
    use RefreshDatabase, WasteBankFixtures;

    private const PASSWORD = 'password'; // UserFactory default

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWasteBank();
        $this->center->forceFill(['verification_status' => 'verified'])->save();
        app(WasteBankService::class)->deposit($this->resident, '8000.00', 'Opening balance for tests');
    }

    private function bank(): WasteBank
    {
        return $this->resident->wasteBank()->first()->refresh();
    }

    private function ask(array $over = [], $as = null)
    {
        return $this->as($as ?? $this->resident)->postJson('/api/v1/waste-bank/redemptions', $over + [
            'amount' => '500.00', 'method' => 'mobile_wallet', 'receiver' => ['provider' => 'bkash', 'number' => '01712345678'], 'password' => self::PASSWORD,
        ]);
    }

    private function cash(string $amount = '500.00'): WasteBankRedemption
    {
        $id = $this->ask(['amount' => $amount, 'method' => 'cash_at_center', 'recycling_center_id' => $this->center->id, 'receiver' => null])->assertCreated()->json('data.id');

        return WasteBankRedemption::findOrFail($id);
    }

    public function test_a_request_holds_the_money_and_only_a_payment_writes_the_ledger(): void
    {
        $id = $this->ask()->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.receiver_masked', 'bKash ••••5678')->json('data.id');
        $b = $this->bank();
        $this->assertSame('500.00', (string) $b->held_balance);
        $this->assertSame('7500.00', $b->available());
        $this->assertSame(1, WasteBankTransaction::count()); // only the opening deposit

        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->as($this->admin2)->postJson("/api/v1/admin/waste-bank/redemptions/{$id}/pay", ['reference_number' => 'BK8XYZ123'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->as($this->admin2)->postJson("/api/v1/admin/waste-bank/redemptions/{$id}/pay", ['reference_number' => 'BK8XYZ123'])->assertStatus(409);

        $b = $this->bank();
        $this->assertSame('7500.00', (string) $b->current_balance);
        $this->assertSame('0.00', (string) $b->held_balance);
        $this->assertSame('500.00', (string) $b->total_redeemed);
        $this->assertSame(1, WasteBankTransaction::query()->where('reference_type', 'redemption')->where('reference_id', $id)->count());
    }

    public function test_one_open_request_at_a_time_so_two_requests_never_spend_the_same_money(): void
    {
        $this->ask(['amount' => '4000.00'])->assertCreated();
        $this->ask(['amount' => '4000.00'])->assertStatus(422);
        $this->assertSame('4000.00', (string) $this->bank()->held_balance);
        // The same request sent twice with its client key is one request.
        $key = 'retry-key-123';
        $r = WasteBankRedemption::query()->sole();
        $r->forceFill(['client_key' => $key])->save();
        $this->ask(['amount' => '4000.00', 'client_key' => $key])->assertCreated()->assertJsonPath('data.id', $r->id);
        $this->assertSame(1, WasteBankRedemption::count());
    }

    public function test_minimum_daily_maximum_and_midnight_in_dhaka(): void
    {
        $this->ask(['amount' => '99.99'])->assertStatus(422)->assertJsonValidationErrors('amount');
        Carbon::setTestNow(Carbon::parse('2027-01-04 23:58', 'Asia/Dhaka'));
        $id = $this->ask(['amount' => '5000.00'])->assertCreated()->json('data.id');
        $this->as($this->resident)->postJson("/api/v1/waste-bank/redemptions/{$id}/cancel")->assertOk();
        // Cancelled requests do not count; but a paid one does. Pay one of 4000 the same day:
        $id2 = $this->ask(['amount' => '4000.00'])->assertCreated()->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$id2}/approve")->assertOk();
        $this->as($this->admin2)->postJson("/api/v1/admin/waste-bank/redemptions/{$id2}/pay", ['reference_number' => 'REF1'])->assertOk();
        $this->ask(['amount' => '1000.01'])->assertStatus(422)->assertJsonValidationErrors('amount');
        // Two minutes later it is the 5th in Dhaka: a new day.
        Carbon::setTestNow(Carbon::parse('2027-01-05 00:01', 'Asia/Dhaka'));
        $this->ask(['amount' => '1000.01'])->assertCreated();
    }

    public function test_the_hold_is_returned_exactly_once(): void
    {
        $id = $this->ask()->json('data.id');
        $this->as($this->resident)->postJson("/api/v1/waste-bank/redemptions/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->as($this->resident)->postJson("/api/v1/waste-bank/redemptions/{$id}/cancel")->assertOk();
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$id}/reject", ['reason' => 'Too late'])->assertStatus(409);
        $this->assertSame('0.00', (string) $this->bank()->held_balance);
        $this->assertSame('8000.00', $this->bank()->available());

        $id2 = $this->ask()->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$id2}/approve")->assertOk();
        // An approved request cannot be cancelled by the resident; it expires after 14 days.
        $this->as($this->resident)->postJson("/api/v1/waste-bank/redemptions/{$id2}/cancel")->assertStatus(409);
        Carbon::setTestNow(now()->addDays(15));
        Artisan::call('ecocycle:expire-waste-bank-redemptions');
        Artisan::call('ecocycle:expire-waste-bank-redemptions');
        $this->assertSame('expired', WasteBankRedemption::find($id2)->status->value);
        $this->assertSame('0.00', (string) $this->bank()->held_balance);
        $this->assertTrue($this->resident->appNotifications()->where('data->dedupe_key', "redemption:{$id2}:expired")->exists());
    }

    public function test_cash_code_hash_only_expiry_and_lock_after_five_wrong_tries(): void
    {
        $r = $this->cash();
        $this->as($this->resident)->postJson("/api/v1/waste-bank/redemptions/{$r->id}/cash-code")->assertStatus(409); // not approved yet
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$r->id}/approve")->assertOk();
        $code = $this->as($this->resident)->postJson("/api/v1/waste-bank/redemptions/{$r->id}/cash-code")->assertOk()->json('data.code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertNotSame($code, $r->fresh()->cash_code_hash);
        $this->assertStringNotContainsString($code, json_encode($r->fresh()->toArray()));

        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 1; $i <= 4; $i++) {
            $this->as($this->manager)->postJson("/api/v1/recycling-center/redemptions/{$r->id}/pay", ['cash_code' => $wrong])->assertStatus(422);
        }
        $this->as($this->manager)->postJson("/api/v1/recycling-center/redemptions/{$r->id}/pay", ['cash_code' => $wrong])->assertStatus(422);
        $this->as($this->manager)->postJson("/api/v1/recycling-center/redemptions/{$r->id}/pay", ['cash_code' => $code])->assertStatus(423); // locked

        $code = $this->as($this->resident)->postJson("/api/v1/waste-bank/redemptions/{$r->id}/cash-code")->assertOk()->json('data.code');
        Carbon::setTestNow(now()->addHours(49));
        $this->as($this->manager)->postJson("/api/v1/recycling-center/redemptions/{$r->id}/pay", ['cash_code' => $code])->assertStatus(422); // expired

        Notification::fake();
        $code = $this->as($this->resident)->postJson("/api/v1/waste-bank/redemptions/{$r->id}/cash-code")->json('data.code');
        $this->as($this->manager)->getJson('/api/v1/recycling-center/redemptions/find?code='.$r->redemption_code)->assertOk()->assertJsonPath('data.amount', '500.00');
        $this->as($this->manager)->postJson("/api/v1/recycling-center/redemptions/{$r->id}/pay", ['cash_code' => $code])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->as($this->manager)->postJson("/api/v1/recycling-center/redemptions/{$r->id}/pay", ['cash_code' => $code])->assertStatus(409);
        Notification::assertSentToTimes($this->resident, RedemptionPaidMail::class, 1);
        $this->assertSame('7500.00', (string) $this->bank()->current_balance);
    }

    public function test_password_verified_email_and_frozen_account(): void
    {
        $this->ask(['password' => 'wrong-password'])->assertStatus(422)->assertJsonValidationErrors('password');
        $unverified = $this->userWithRole(RoleSlug::Resident, ['email_verified_at' => null]);
        app(WasteBankService::class)->deposit($unverified, '500.00');
        $this->ask([], $unverified)->assertForbidden();

        app(WasteBankService::class)->freeze($this->bank(), $this->admin, 'Checking');
        $this->ask()->assertForbidden();
        $this->assertSame(0, WasteBankRedemption::count());
    }

    public function test_above_the_limit_the_approver_cannot_pay_and_staff_never_handle_their_own(): void
    {
        $id = $this->ask(['amount' => '1000.01'])->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$id}/approve")->assertOk();
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$id}/pay", ['reference_number' => 'X1'])->assertForbidden();
        $this->as($this->admin2)->postJson("/api/v1/admin/waste-bank/redemptions/{$id}/pay", ['reference_number' => 'X1'])->assertOk();

        // 1000.00 exactly: the same admin may approve and pay.
        $id2 = $this->ask(['amount' => '1000.00'])->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$id2}/approve")->assertOk();
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$id2}/pay", ['reference_number' => 'X2'])->assertOk();

        // An admin's own request.
        $this->admin->forceFill(['email_verified_at' => now()])->save();
        $this->admin->roles()->attach(Role::where('slug', 'resident')->value('id'));
        app(WasteBankService::class)->deposit($this->admin, '300.00');
        $own = $this->ask(['amount' => '200.00'], $this->admin)->assertCreated()->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$own}/approve")->assertForbidden();
    }

    public function test_managers_pay_cash_only_at_their_own_center(): void
    {
        $r = $this->cash();
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$r->id}/approve")->assertOk();
        $code = $this->as($this->resident)->postJson("/api/v1/waste-bank/redemptions/{$r->id}/cash-code")->json('data.code');
        $otherManager = $this->userWithRole(RoleSlug::RecyclingCenterManager);
        RecyclingCenter::factory()->create(['manager_id' => $otherManager->id, 'verification_status' => 'verified']);

        $this->as($otherManager)->getJson('/api/v1/recycling-center/redemptions/find?code='.$r->redemption_code)->assertNotFound();
        $this->as($otherManager)->postJson("/api/v1/recycling-center/redemptions/{$r->id}/pay", ['cash_code' => $code])->assertNotFound();
        $this->as($this->resident)->getJson('/api/v1/recycling-center/redemptions')->assertForbidden();
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$r->id}/pay", ['reference_number' => 'CASH'])->assertStatus(422);
        $this->assertSame('approved', $r->fresh()->status->value);
    }

    public function test_receiver_details_are_hidden_from_json_lists_notifications_and_the_audit_log(): void
    {
        $number = '01712345678';
        $id = $this->ask(['receiver' => ['provider' => 'nagad', 'number' => $number]])->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/waste-bank/redemptions/{$id}/approve")->assertOk();
        $this->as($this->admin2)->postJson("/api/v1/admin/waste-bank/redemptions/{$id}/pay", ['reference_number' => 'NG123'])->assertOk();

        foreach ([
            $this->as($this->resident)->getJson('/api/v1/waste-bank/redemptions')->getContent(),
            $this->as($this->resident)->getJson("/api/v1/waste-bank/redemptions/{$id}")->getContent(),
            $this->as($this->admin)->getJson('/api/v1/admin/waste-bank/redemptions')->getContent(),
            $this->as($this->admin)->getJson("/api/v1/admin/waste-bank/redemptions/{$id}")->getContent(),
            $this->as($this->resident)->get('/api/v1/waste-bank/transactions/export')->getContent(),
            json_encode(AuditLog::query()->get(['old_values', 'new_values'])->toArray()),
            json_encode(AppNotification::query()->get(['title', 'message', 'data'])->toArray()),
            json_encode(WasteBankRedemption::find($id)->toArray()),
        ] as $text) {
            $this->assertStringNotContainsString($number, (string) $text);
        }
        $raw = \DB::table('waste_bank_redemptions')->where('id', $id)->value('receiver_details');
        $this->assertStringNotContainsString($number, $raw); // encrypted at rest

        // Permitted staff open it on the detail page; the opening is audited.
        $this->as($this->admin)->getJson("/api/v1/admin/waste-bank/redemptions/{$id}/receiver")->assertOk()->assertJsonPath('data.receiver.number', $number);
        $this->assertTrue(AuditLog::query()->where('action', 'waste_bank_receiver_viewed')->where('user_id', $this->admin->id)->exists());
        $this->as($this->manager)->getJson("/api/v1/admin/waste-bank/redemptions/{$id}/receiver")->assertForbidden();
        $log = @file_get_contents(storage_path('logs/laravel.log')) ?: '';
        $this->assertStringNotContainsString($number, $log);
    }
}
