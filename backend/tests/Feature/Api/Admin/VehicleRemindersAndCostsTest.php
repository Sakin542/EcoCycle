<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\RoleSlug;
use App\Models\Collector;
use App\Models\CollectorVehicleAssignment;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleDocumentReminder;
use App\Models\VehicleFuelLog;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleUsageLog;
use App\Notifications\WorkflowUpdateNotification;
use App\Services\CollectionAgentService;
use App\Services\VehicleCostReportService;
use App\Services\VehicleReminderService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** STEP 12: expiry reminders, the cost per km report, its CSV and the sample data. */
class VehicleRemindersAndCostsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:00', 'Asia/Dhaka'));
        $this->admin = $this->userWithRole(RoleSlug::Admin);
    }

    private function vehicle(array $attributes = []): Vehicle
    {
        $vehicle = Vehicle::factory()->create($attributes + ['vehicle_type' => 'van', 'capacity' => 1500, 'energy_type' => 'diesel']);
        $this->forgetAuthenticatedUser();

        return $vehicle;
    }

    private function doc(Vehicle $v, string $expires, array $extra = []): VehicleDocument
    {
        return VehicleDocument::forceCreate($extra + ['vehicle_id' => $v->id, 'type' => 'insurance', 'expires_on' => $expires, 'cost' => 0]);
    }

    private function runOn(string $day): array
    {
        return app(VehicleReminderService::class)->run(CarbonImmutable::parse($day, 'Asia/Dhaka')->startOfDay());
    }

    private function fuel(Vehicle $v, string $at, float $km, float $qty, float $price, bool $full = true, array $extra = []): VehicleFuelLog
    {
        return VehicleFuelLog::forceCreate($extra + [
            'vehicle_id' => $v->id, 'filled_at' => Carbon::parse($at, 'Asia/Dhaka')->utc(), 'energy_type' => 'diesel', 'unit' => 'litre',
            'quantity' => $qty, 'unit_price' => $price, 'total_cost' => $qty * $price, 'odometer_km' => $km, 'is_full_tank' => $full,
        ]);
    }

    public function test_reminders_follow_the_stages_once_each(): void
    {
        $collector = Collector::factory()->create();
        $van = $this->vehicle();
        app(CollectionAgentService::class)->assignVehicle($collector, $van);
        $this->doc($van, '2027-02-03'); // 30 days after 2027-01-04
        $this->forgetAuthenticatedUser();

        $this->assertSame(1, $this->runOn('2027-01-04')['sent']); // before_30: admin in-app only
        $this->assertSame(0, $this->runOn('2027-01-04')['sent']); // run twice: nothing more
        Notification::assertNothingSent();
        $this->assertSame(0, $this->runOn('2027-01-10')['sent']); // between stages
        $this->assertSame(1, $this->runOn('2027-01-20')['sent']); // before_14
        $this->assertSame(2, $this->runOn('2027-01-27')['sent']); // before_7: admin (+ email) and collector
        Notification::assertSentTo($this->admin, WorkflowUpdateNotification::class);
        Notification::assertNotSentTo($collector->user, WorkflowUpdateNotification::class);
        $this->assertTrue($collector->user->appNotifications()->where('data->stage', 'before_7')->exists());
        $this->assertSame(2, $this->runOn('2027-02-02')['sent']); // before_1
        $this->assertSame(2, $this->runOn('2027-02-03')['sent']); // due (expiry day)
        $this->assertSame(0, $this->runOn('2027-02-06')['sent']); // still the "due" stage
        $this->assertSame(2, $this->runOn('2027-02-10')['sent']); // overdue_1
        $this->assertSame(0, $this->runOn('2027-02-12')['sent']);
        $this->assertSame(2, $this->runOn('2027-02-17')['sent']); // overdue_2
        $this->assertSame(['before_30', 'before_14', 'before_7', 'before_1', 'due', 'overdue_1', 'overdue_2'],
            VehicleDocumentReminder::where('user_id', $this->admin->id)->orderBy('id')->pluck('stage')->all());
    }

    public function test_missed_days_send_only_the_current_stage_and_skip_renewed_or_retired(): void
    {
        $van = $this->vehicle();
        $old = $this->doc($van, '2027-01-14'); // 10 days away on 2027-01-04
        $this->assertSame(1, $this->runOn('2027-01-04')['sent']);
        $this->assertSame('before_14', VehicleDocumentReminder::sole()->stage); // not before_30 too

        // Renewed: the old one is skipped; the new one has no reminder yet (far away).
        $new = $this->doc($van, '2028-01-14');
        $old->forceFill(['renewed_by_id' => $new->id])->save();
        $this->assertSame(0, $this->runOn('2027-01-13')['sent']);

        $retired = $this->vehicle(['current_status' => 'retired']);
        $this->doc($retired, '2027-01-05');
        $archived = $this->vehicle();
        $this->doc($archived, '2027-01-05');
        $archived->delete();
        $noExpiry = $this->vehicle();
        $this->doc($noExpiry, '2027-01-05', ['expires_on' => null]);
        $this->assertSame(0, $this->runOn('2027-01-05')['sent']);
    }

    public function test_the_command_runs(): void
    {
        $van = $this->vehicle();
        $this->doc($van, '2027-01-05');
        $this->artisan('ecocycle:send-vehicle-document-reminders')->expectsOutputToContain('1 reminder(s) sent')->assertSuccessful();
        $this->artisan('ecocycle:send-vehicle-document-reminders')->expectsOutputToContain('0 reminder(s) sent')->assertSuccessful();
    }

    public function test_cost_per_km_with_known_numbers_and_the_fleet_total(): void
    {
        $a = $this->vehicle(['vehicle_code' => 'VEH-A']);
        $this->fuel($a, '2026-12-31 08:00', 1000, 10, 100);           // before the period: start reading
        $this->fuel($a, '2027-01-10 08:00', 1200, 20, 100);           // 2000
        $this->fuel($a, '2027-01-20 08:00', 1500, 30, 100);           // 3000
        $this->fuel($a, '2027-01-21 08:00', 9999, 99, 101, extra: ['voided_at' => now()]); // ignored
        VehicleMaintenanceRecord::forceCreate(['vehicle_id' => $a->id, 'type' => 'service', 'title' => 'Service', 'status' => 'completed',
            'completed_at' => Carbon::parse('2027-01-15 12:00', 'Asia/Dhaka')->utc(), 'cost' => 1500]);
        VehicleMaintenanceRecord::forceCreate(['vehicle_id' => $a->id, 'type' => 'repair', 'title' => 'Cancelled', 'status' => 'cancelled', 'cost' => 999,
            'completed_at' => Carbon::parse('2027-01-16 12:00', 'Asia/Dhaka')->utc()]);
        // 3650 over 365 days = 10 a day: 310 in January, 280 in February.
        $this->doc($a, '2027-06-30', ['starts_on' => '2026-07-01', 'cost' => 3650]);

        $b = $this->vehicle(['vehicle_code' => 'VEH-B']);
        $this->fuel($b, '2027-01-12 08:00', 300, 5, 100);             // only one reading: no distance
        $c = $this->vehicle(['vehicle_code' => 'VEH-C']);             // nothing at all

        $this->forgetAuthenticatedUser();
        $report = $this->withTokenFor($this->admin)->getJson('/api/v1/admin/vehicles/cost-report?from=2027-01-01&to=2027-01-31')->assertOk()->json('data');
        $rows = collect($report['vehicles'])->keyBy('vehicle.vehicle_code');

        $this->assertEquals(500, $rows['VEH-A']['distance_km']);
        $this->assertEquals(5000, $rows['VEH-A']['fuel_cost']);
        $this->assertEquals(1500, $rows['VEH-A']['maintenance_cost']);
        $this->assertEquals(310, $rows['VEH-A']['document_cost']);
        $this->assertEquals(6500, $rows['VEH-A']['running_cost']);
        $this->assertEquals(13, $rows['VEH-A']['running_cost_per_km']);
        $this->assertEquals(13.62, $rows['VEH-A']['total_cost_per_km']);
        $this->assertEquals(10, $rows['VEH-A']['km_per_unit']); // 500 km on 50 litres between full tanks

        $this->assertNull($rows['VEH-B']['total_cost_per_km']);
        $this->assertStringContainsString('Only one odometer reading', $rows['VEH-B']['reason']);
        $this->assertNull($rows['VEH-C']['distance_km']);
        $this->assertSame('No odometer reading in this period.', $rows['VEH-C']['reason']);

        // Fleet: total cost of vehicles with a distance / their distance (not an average).
        $this->assertEquals(500, $report['fleet']['distance_km']);
        $this->assertEquals(7310, $report['fleet']['total_cost']);
        $this->assertEquals(13.62, $report['fleet']['total_cost_per_km']);
        $this->assertCount(6, $report['monthly']);

        $feb = $this->withTokenFor($this->admin)->getJson('/api/v1/admin/vehicles/cost-report?from=2027-02-01&to=2027-02-28&vehicle_id='.$a->id)->json('data');
        $this->assertEquals(280, $feb['vehicles'][0]['document_cost']);
        $this->assertNull($feb['vehicles'][0]['total_cost_per_km']);
        $this->assertNull($feb['fleet']['total_cost_per_km']);
        $this->assertStringContainsString('Not enough data', $feb['fleet']['reason']);
    }

    public function test_csv_export_matches_and_is_safe_against_formulas(): void
    {
        $a = $this->vehicle(['vehicle_code' => 'VEH-X', 'registration_number' => '=HYPERLINK("http://evil")']);
        $this->fuel($a, '2027-01-02 08:00', 100, 10, 100);
        $this->fuel($a, '2027-01-03 08:00', 200, 10, 100);
        $this->forgetAuthenticatedUser();

        $csv = $this->withTokenFor($this->admin)->get('/api/v1/admin/vehicles/cost-report/csv?from=2027-01-01&to=2027-01-31')->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertStringContainsString('VEH-X', $csv);
        $this->assertStringContainsString('Fleet', $csv);

        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->userWithRole(RoleSlug::CollectionAgent))->get('/api/v1/admin/vehicles/cost-report/csv')->assertForbidden();
    }

    public function test_the_sample_data_can_be_seeded_twice(): void
    {
        $this->app['env'] = 'local';
        $this->seed(DatabaseSeeder::class);
        $counts = fn () => [Vehicle::withTrashed()->count(), VehicleDocument::count(), VehicleFuelLog::count(), VehicleMaintenanceRecord::count(), VehicleUsageLog::count()];
        $first = $counts();
        $this->assertSame([4, 8, 8, 3, 5], $first);

        // Staff changes survive a restart (the seeder runs on every container start).
        $v = Vehicle::where('vehicle_code', 'VEH-0004')->first();
        $v->forceFill(['current_status' => 'maintenance', 'brand' => 'Changed'])->save();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($first, $counts());
        $this->assertSame('maintenance', $v->refresh()->current_status->value);
        $this->assertSame('Changed', $v->brand);

        // The expired insurance is on VEH-0004, which no sample collector drives, and the
        // samples give a real cost per km.
        $expired = VehicleDocument::where('expires_on', '<', now('Asia/Dhaka')->toDateString())->get();
        $this->assertSame(['VEH-0004'], $expired->map(fn ($d) => $d->vehicle->vehicle_code)->unique()->values()->all());
        $this->assertFalse(CollectorVehicleAssignment::whereNull('released_at')->where('vehicle_id', $v->id)->exists());
        $report = app(VehicleCostReportService::class)->report(['from' => now('Asia/Dhaka')->subDays(30)->toDateString(), 'to' => now('Asia/Dhaka')->toDateString()]);
        $this->assertNotNull(collect($report['vehicles'])->firstWhere('vehicle.vehicle_code', 'VEH-0001')['total_cost_per_km']);
    }
}
