<?php

namespace Tests\Feature\Database;

use App\Models\WasteBank;
use App\Models\WasteCategory;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        // Ledgers balance: each cached waste-bank balance equals the sum of its entries.
        foreach (WasteBank::all() as $bank) {
            $sum = DB::table('waste_bank_transactions')->where('waste_bank_id', $bank->id)
                ->selectRaw("SUM(CASE WHEN direction = 'credit' THEN amount ELSE -amount END) AS total")->value('total');
            $this->assertSame($bank->current_balance, number_format((float) $sum, 2, '.', ''));
        }
    }

    public function test_sample_accounts_and_data_are_not_seeded_outside_local(): void
    {
        $this->seed(DatabaseSeeder::class);    // APP_ENV=testing

        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('collection_requests')->count());
        $this->assertGreaterThan(0, DB::table('waste_items')->count());
    }
}
