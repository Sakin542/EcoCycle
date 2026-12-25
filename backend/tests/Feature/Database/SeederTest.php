<?php

namespace Tests\Feature\Database;

use App\Models\WasteBank;
use App\Models\WasteCategory;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = [
        'users', 'roles', 'permissions', 'addresses', 'waste_categories', 'waste_items', 'collectors', 'vehicles',
        'collector_vehicle_assignments', 'recycling_centers', 'smart_bins', 'smart_bin_readings', 'collection_requests',
        'collections', 'waste_tracking', 'recycling_transactions', 'waste_transactions', 'rewards', 'waste_banks',
        'waste_bank_transactions', 'organizations', 'organization_users', 'cleanup_events', 'cleanup_event_participants',
        'waste_reports', 'complaints', 'user_notifications', 'audit_logs',
        // STEP 17
        'recycling_center_materials', 'recycling_center_hours', 'recycling_center_special_hours',
        'recycling_center_reviews', 'recycling_processing_logs',
        // STEP 18
        'recycling_submissions', 'recycling_submission_items', 'recycling_submission_histories', 'material_grading_guides',
        // STEP 19
        'material_prices', 'waste_bank_deposits', 'waste_bank_deposit_items', 'waste_bank_redemptions', 'waste_bank_redemption_histories',
    ];

    /** @return array<string, int> */
    private function counts(): array
    {
        return collect(self::TABLES)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    public function test_the_full_seed_is_complete_repeatable_and_consistent(): void
    {
        $this->app['env'] = 'local';               // sample data only seeds locally
        config(['ecocycle.dev_seed_password' => 'TestOnlyPass123']);

        $this->seed(DatabaseSeeder::class);
        $first = $this->counts();
        $this->seed(DatabaseSeeder::class);

        $this->assertSame($first, $this->counts(), 'Re-seeding changed row counts.');

        // The spec's categories and the five roles exist.
        $this->assertSame(5, $first['roles']);
        foreach (['organic', 'plastic', 'paper', 'glass', 'metal', 'e-waste', 'hazardous', 'construction', 'general-waste'] as $slug) {
            $this->assertTrue(WasteCategory::where('slug', $slug)->exists(), "Missing category {$slug}");
        }

        // Every table the spec asks to seed has rows.
        foreach (['waste_items', 'addresses', 'collectors', 'vehicles', 'recycling_centers', 'smart_bins',
            'collection_requests', 'collections', 'cleanup_events', 'rewards', 'waste_banks'] as $table) {
            $this->assertGreaterThan(0, $first[$table], "{$table} is empty");
        }

        // STEP 17: centers have hours, materials, records and reviews; one application is pending.
        foreach (['recycling_center_materials', 'recycling_center_hours', 'recycling_center_reviews', 'recycling_processing_logs'] as $table) {
            $this->assertGreaterThan(0, $first[$table], "{$table} is empty");
        }
        $this->assertSame(1, DB::table('recycling_centers')->where('verification_status', 'pending')->count());
        $this->assertSame(0, DB::table('recycling_centers')->whereNull('center_code')->count());

        // Ledgers balance: each cached waste-bank balance equals the sum of its entries.
        foreach (WasteBank::all() as $bank) {
            $sum = DB::table('waste_bank_transactions')->where('waste_bank_id', $bank->id)
                ->selectRaw("SUM(CASE WHEN direction = 'credit' THEN amount ELSE -amount END) AS total")->value('total');
            $this->assertSame($bank->current_balance, number_format((float) $sum, 2, '.', ''));
        }

        // STEP 19: example prices, one deposit, payouts; seeding twice never adds money; the check agrees.
        $this->assertGreaterThan(0, DB::table('material_prices')->where('source', 'sample')->count());
        $this->assertSame(0, DB::table('material_prices')->where('source', 'sample')->where(fn ($q) => $q->whereNull('note')->orWhere('note', 'not like', '%Not a market price%'))->count());
        $this->assertSame(1, $first['waste_bank_deposits']);
        $this->assertSame(2, $first['waste_bank_redemptions']);
        $this->assertSame(0, Artisan::call('ecocycle:check-waste-bank'), Artisan::output());
    }

    public function test_reseeding_keeps_recycling_center_changes(): void
    {
        $this->app['env'] = 'local';
        config(['ecocycle.dev_seed_password' => 'TestOnlyPass123']);
        $this->seed(DatabaseSeeder::class);

        DB::table('recycling_centers')->where('registration_number', 'RC-DEV-0001')
            ->update(['name' => 'Renamed by an admin', 'operating_status' => 'full', 'phone' => '+8801711111111']);
        DB::table('recycling_center_hours')->where('weekday', 1)->delete();

        $this->seed(DatabaseSeeder::class);

        $center = DB::table('recycling_centers')->where('registration_number', 'RC-DEV-0001')->first();
        $this->assertSame('Renamed by an admin', $center->name);
        $this->assertSame('full', $center->operating_status);
        $this->assertSame('+8801711111111', $center->phone);
        $this->assertSame(0, DB::table('recycling_center_hours')->where('recycling_center_id', $center->id)->where('weekday', 1)->count());
    }

    public function test_sample_accounts_and_data_are_not_seeded_outside_local(): void
    {
        $this->seed(DatabaseSeeder::class);    // APP_ENV=testing

        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('collection_requests')->count());
        $this->assertGreaterThan(0, DB::table('waste_items')->count());
    }
}
