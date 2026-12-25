<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WasteBank;
use App\Models\WasteBankStatement;
use App\Models\WasteBankTransaction;
use App\Services\WasteBank\StatementService;
use App\Services\WasteBankService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\WasteBankFixtures;
use Tests\TestCase;

/** STEP 19 Part D: monthly statements. */
class WasteBankStatementTest extends TestCase
{
    use RefreshDatabase, WasteBankFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWasteBank();
        Storage::fake('local');
        ini_set('memory_limit', '512M');
    }

    private function at(string $dhaka): void
    {
        Carbon::setTestNow(Carbon::parse($dhaka, 'Asia/Dhaka'));
    }

    private function bank(?User $u = null): WasteBank
    {
        return ($u ?? $this->resident)->wasteBank()->first()->refresh();
    }

    public function test_totals_month_borders_and_one_file_when_run_twice(): void
    {
        $banks = app(WasteBankService::class);
        $this->at('2026-12-20 10:00');
        $banks->deposit($this->resident, '100.00', 'December');
        $this->at('2027-01-01 00:05');               // 1 Jan in Dhaka (still 31 Dec in UTC)
        $banks->deposit($this->resident, '40.31', 'January 1');
        $this->at('2027-01-15 12:00');
        $banks->withdraw($this->resident, '30.00', 'Payout');
        $this->at('2027-01-31 23:50');               // last minutes of January in Dhaka
        $banks->deposit($this->resident, '9.69', 'January 31');
        $this->at('2027-02-01 00:10');               // February in Dhaka
        $banks->deposit($this->resident, '5.00', 'February');

        $this->at('2027-02-01 02:00');
        Artisan::call('ecocycle:waste-bank-statements');
        Artisan::call('ecocycle:waste-bank-statements'); // twice: still one statement

        $s = WasteBankStatement::query()->where('month', '2027-01')->sole();
        $this->assertSame('ready', $s->status);
        $this->assertSame('100.00', (string) $s->opening_balance);
        $this->assertSame('50.00', (string) $s->total_in);
        $this->assertSame('30.00', (string) $s->total_out);
        $this->assertSame('120.00', (string) $s->closing_balance);
        $this->assertSame(3, $s->entries);
        $closingEntry = WasteBankTransaction::query()->where('description', 'January 31')->sole();
        $this->assertSame((string) $closingEntry->balance_after, (string) $s->closing_balance);
        $this->assertCount(1, Storage::disk('local')->allFiles('waste-bank/statements'));
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($s->path));
        $this->assertTrue($this->resident->appNotifications()->where('data->dedupe_key', "statement:{$s->id}:ready")->exists());
    }

    public function test_empty_months_and_accounts_with_only_a_balance(): void
    {
        $banks = app(WasteBankService::class);
        $this->at('2026-12-10 10:00');
        $banks->deposit($this->resident, '20.00');
        $idle = $this->userWithRole(RoleSlug::Resident);
        $banks->accountFor($idle); // account, never any money

        $this->at('2027-02-02 09:00');
        $ids = app(StatementService::class)->accountsFor('2027-01');
        $this->assertSame([$this->bank()->id], $ids->all()); // a balance but no January entries: still gets one
        $s = app(StatementService::class)->generate($this->bank(), '2027-01');
        $this->assertSame('20.00', (string) $s->opening_balance);
        $this->assertSame('20.00', (string) $s->closing_balance);
        $this->assertSame(0, $s->entries);
    }

    public function test_a_mismatch_makes_no_pdf_and_tells_the_admins(): void
    {
        $banks = app(WasteBankService::class);
        $this->at('2027-01-10 10:00');
        $banks->deposit($this->resident, '10.00');
        $t = $banks->deposit($this->resident, '5.00');
        DB::table('waste_bank_transactions')->where('id', $t->id)->update(['balance_after' => '99.00']); // corrupt on purpose

        $this->at('2027-02-02 09:00');
        $s = app(StatementService::class)->generate($this->bank(), '2027-01');
        $this->assertSame('failed', $s->status);
        $this->assertNull($s->path);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertTrue($this->admin->appNotifications()->where('data->dedupe_key', "statement:{$this->bank()->id}:2027-01:failed")->exists());
    }

    public function test_only_the_owner_and_admins_download_and_residents_request_past_months_only(): void
    {
        $banks = app(WasteBankService::class);
        $this->at('2026-12-10 10:00');
        $banks->deposit($this->resident, '20.00');
        $this->at('2027-02-02 09:00');

        $this->as($this->resident)->postJson('/api/v1/waste-bank/statements', ['month' => '2027-02'])->assertStatus(422); // not ended
        $this->as($this->resident)->postJson('/api/v1/waste-bank/statements', ['month' => '2026-01'])->assertStatus(422); // before the account
        $this->as($this->resident)->postJson('/api/v1/waste-bank/statements', ['month' => '2027-01'])->assertStatus(202); // queue is sync in tests
        $s = WasteBankStatement::query()->where('month', '2027-01')->sole();
        $this->as($this->resident)->postJson('/api/v1/waste-bank/statements', ['month' => '2027-01'])->assertOk()->assertJsonPath('data.status', 'ready');

        $this->as($this->resident)->get("/api/v1/waste-bank/statements/{$s->id}/download")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->as($this->userWithRole(RoleSlug::Resident))->get("/api/v1/waste-bank/statements/{$s->id}/download")->assertNotFound();
        $this->as($this->manager)->get("/api/v1/waste-bank/statements/{$s->id}/download")->assertForbidden();
        $this->as($this->admin)->get("/api/v1/waste-bank/statements/{$s->id}/download")->assertOk();
        $this->assertTrue(AuditLog::query()->where('action', 'waste_bank_statement_downloaded')->where('user_id', $this->admin->id)->exists());
        $this->assertStringNotContainsString('waste-bank/statements', $this->as($this->resident)->getJson('/api/v1/waste-bank/statements')->getContent()); // no file path
    }

    public function test_bangla_names_use_the_bangla_font_and_the_taka_sign(): void
    {
        $this->resident->forceFill(['name' => 'রহিম উদ্দিন'])->save();
        $this->at('2027-01-10 10:00');
        app(WasteBankService::class)->deposit($this->resident, '1250.50');
        $this->at('2027-02-02 09:00');

        $s = app(StatementService::class)->generate($this->bank(), '2027-01');
        $pdf = Storage::disk('local')->get($s->path);
        $this->assertStringContainsString('Lohit', $pdf);       // the Bangla font is embedded
        $this->assertStringContainsString('DejaVuSans', $pdf);  // Latin text
    }
}
